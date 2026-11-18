<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\OtpService;
use App\Modules\Identity\Services\RegistrationPasses;
use App\Modules\Identity\Services\SessionIssuer;
use App\Modules\Identity\Services\TermsAcceptances;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Signup: verify the code, create the one account, sign in on this device (ACC01, ACC02).
 * The phone number is always the login. A code sent by SMS confirms the phone; one
 * sent by email (chosen at sign-up) confirms that email and saves it on the account.
 *
 * Never two accounts for one phone: nothing is created before this last step, the
 * phone (and email) columns are unique, and a pass is used under a lock. When the
 * answer to this step is lost (bad network) and the same pass is sent again with
 * the same password, the account it created is signed in instead of failing.
 */
class RegisterUser
{
    public function __construct(
        private readonly OtpService $otp,
        private readonly SessionIssuer $sessions,
        private readonly RegistrationPasses $passes,
        private readonly TermsAcceptances $terms,
    ) {}

    /**
     * @param  array{first_name: string, last_name: string, phone: string, password: string, code?: ?string, registration_token?: ?string, device: array{id: string, platform: string}}  $data
     * @return array{user: User, token: ?string, replayed: bool}
     */
    public function handle(array $data, Request $request): array
    {
        if (empty($data['registration_token'])) {
            $challenge = $this->otp->verify($data['phone'], OtpPurpose::Register, (string) $data['code']);

            return $this->create($data, $challenge->channel === 'email' ? $challenge->email : null, $request);
        }

        $token = (string) $data['registration_token'];

        // One request per pass at a time, so a double tap can't race itself.
        return $this->passes->exclusively($token, function () use ($token, $data, $request) {
            $pass = $this->passes->claim($token, $data['phone']);

            if ($pass === null) {
                return $this->replay($token, $data, $request) ?? throw ApiException::field('registration_expired', 'code');
            }

            $result = $this->create($data, $pass['channel'] === 'email' ? $pass['email'] : null, $request);
            $this->passes->markUsed($token, $result['user']);

            return $result;
        });
    }

    /**
     * The same pass, phone and password again after the account was made: the
     * first answer was lost, so sign this device in to that account.
     *
     * @param  array{phone: string, password: string, device: array{id: string, platform: string}}  $data
     * @return array{user: User, token: ?string, replayed: bool}|null
     */
    private function replay(string $token, array $data, Request $request): ?array
    {
        $user = $this->passes->createdAccount($token, $data['phone']);
        if ($user === null || ! Hash::check($data['password'], $user->password)) {
            return null;
        }

        return ['user' => $user, 'token' => $this->sessions->issue($user, $data['device'], $request), 'replayed' => true];
    }

    /**
     * @param  array{first_name: string, last_name: string, phone: string, password: string, device: array{id: string, platform: string}}  $data
     * @return array{user: User, token: ?string, replayed: bool}
     */
    private function create(array $data, ?string $email, Request $request): array
    {
        if (User::withTrashed()->where('phone', $data['phone'])->exists()) {
            throw ApiException::field('phone_taken', 'phone');
        }
        if ($email !== null && User::withTrashed()->where('email', $email)->exists()) {
            throw ApiException::field('email_taken', 'email');
        }

        try {
            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'phone' => $data['phone'],
                'email' => $email,
                'password' => $data['password'],
                'locale' => app()->getLocale(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ApiException::field('phone_taken', 'phone');
        }

        $user->forceFill($email !== null ? ['email_verified_at' => now()] : ['phone_verified_at' => now()])->save();

        $this->terms->accept($user);
        $token = $this->sessions->issue($user, $data['device'], $request);
        Audit::record('user.registered', $user, actor: $user);

        return ['user' => $user, 'token' => $token, 'replayed' => false];
    }
}
