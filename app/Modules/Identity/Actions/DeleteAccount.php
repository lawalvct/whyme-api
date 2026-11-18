<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Catalogue\Services\CatalogueAccountClosure;
use App\Modules\Disputes\Services\DisputesAccountClosure;
use App\Modules\Identity\Contracts\AccountClosure;
use App\Modules\Identity\Models\OtpChallenge;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Services\JobsAccountClosure;
use App\Modules\Messaging\Services\MessagingAccountClosure;
use App\Modules\Notifications\Services\NotificationsAccountClosure;
use App\Modules\Orders\Services\OrdersAccountClosure;
use App\Modules\Payouts\Services\PayoutsAccountClosure;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use App\Modules\Requests\Services\RequestsAccountClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Deletes an account at the person's request (ACC05, NFR05, AT58; store requirement). Blocked while
 * an order, service request, problem report or payout is still open, so no money is left without
 * an owner. Then each module removes or anonymises its part, the account's name, phone, email and
 * password are wiped, every session ends, and the record is soft-deleted. Orders, payments and
 * payouts stay without personal details, for refunds, disputes and accounting. The same phone
 * number can sign up again as a new account.
 */
class DeleteAccount
{
    /** @var list<class-string<AccountClosure>> */
    private const MODULES = [
        OrdersAccountClosure::class,
        DisputesAccountClosure::class,
        RequestsAccountClosure::class,
        PayoutsAccountClosure::class,
        CatalogueAccountClosure::class,
        MessagingAccountClosure::class,
        JobsAccountClosure::class,
        NotificationsAccountClosure::class,
    ];

    /** @return array<string, int> What must be finished first, as code => how many. Empty when it can go. */
    public function blockers(User $user): array
    {
        $found = [];
        foreach ($this->modules() as $module) {
            $found += $module->blockers($user);
        }

        return $found;
    }

    public function handle(User $user, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ApiException::field('password_incorrect', 'password');
        }

        DB::transaction(function () use ($user) {
            $fresh = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            // Checked again under the lock: an order may have been paid since the page loaded.
            $blockers = $this->blockers($fresh);
            if ($blockers !== []) {
                throw new ApiException('account_deletion_blocked', 409, data: ['blockers' => $blockers]);
            }

            foreach ($this->modules() as $module) {
                $module->close($fresh);
            }

            $phone = $fresh->phone;
            $fresh->tokens()->delete();
            $fresh->devices()->delete();
            OtpChallenge::where('phone', $phone)->delete();

            $fresh->forceFill([
                'first_name' => 'Deleted',
                'last_name' => 'Account',
                'phone' => 'deleted-'.substr((string) $fresh->getKey(), -12),
                'phone_verified_at' => null,
                'email' => null,
                'email_verified_at' => null,
                'password' => Hash::make(Str::random(48)),
                'remember_token' => null,
                'version' => $fresh->version + 1,
            ])->save();
            $fresh->delete();

            // No personal details in the audit entry: only that it happened, and by whom.
            Audit::record('user.deleted', $fresh, new: ['by' => 'user'], actor: $fresh);
        });
    }

    /** @return list<AccountClosure> */
    private function modules(): array
    {
        return array_map(fn (string $class) => app($class), self::MODULES);
    }
}
