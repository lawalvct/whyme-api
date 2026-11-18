<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\Sms\ArraySmsGateway;
use App\Modules\Identity\Services\Sms\SmsDeliveryFailed;
use App\Modules\Identity\Services\Sms\SmsGateway;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+2348031234567';

    private ArraySmsGateway $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LanguageSeeder::class);
        $this->sms = new ArraySmsGateway;
        $this->app->instance(SmsGateway::class, $this->sms);
    }

    public function test_signup_with_sms_code_creates_one_account_and_a_device_token(): void
    {
        $response = $this->register()
            ->assertCreated()
            ->assertJsonPath('data.user.phone', self::PHONE)
            ->assertJsonPath('data.user.locale', 'en')
            ->assertJsonPath('data.user.version', 1);

        $this->assertNotEmpty($response->json('data.token'));
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('user_devices', ['device_id' => 'device-android-0001', 'platform' => 'android']);
    }

    public function test_signup_saves_the_language_the_app_was_using(): void
    {
        $this->withHeader('Accept-Language', 'ig');

        $this->register()->assertCreated()->assertJsonPath('data.user.locale', 'ig');
    }

    public function test_wrong_code_is_rejected_and_the_attempt_is_counted(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();
        $wrong = $this->sms->lastCodeFor(self::PHONE) === '000000' ? '111111' : '000000';

        $this->postJson('/api/v1/auth/register', $this->registration($wrong))
            ->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid')
            ->assertJsonStructure(['fields' => ['code']]);

        $this->assertDatabaseHas('otp_challenges', ['phone' => self::PHONE, 'attempts' => 1]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_otp_response_does_not_reveal_whether_a_phone_has_an_account(): void
    {
        User::factory()->create(['phone' => self::PHONE]);

        $existing = $this->postJson('/api/v1/auth/otp', ['phone' => '08031234567', 'purpose' => 'register'])->assertAccepted();
        $unknown = $this->postJson('/api/v1/auth/otp', ['phone' => '08039876543', 'purpose' => 'register'])->assertAccepted();

        $this->assertSame($existing->json(), $unknown->json());
        // The existing user gets a "sign in instead" SMS, not a code.
        $this->assertNull($this->sms->lastCodeFor(self::PHONE));
        $this->assertCount(2, $this->sms->sent);
    }

    public function test_sign_in_on_a_known_device_returns_a_token(): void
    {
        $this->register()->assertCreated();

        $this->login()->assertOk()->assertJsonPath('data.user.phone', self::PHONE);
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->register()->assertCreated();

        $this->login(password: 'not-the-password')
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_a_new_device_needs_an_sms_code(): void
    {
        $this->register()->assertCreated();

        $this->login(deviceId: 'device-ios-0002')
            ->assertStatus(202)
            ->assertJsonPath('data.otp_required', true);

        $this->login(deviceId: 'device-ios-0002', code: $this->sms->lastCodeFor(self::PHONE))
            ->assertOk();

        $this->assertDatabaseCount('user_devices', 2);
    }

    public function test_password_reset_signs_out_every_device(): void
    {
        $this->register()->assertCreated();
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->postJson('/api/v1/auth/otp', ['phone' => self::PHONE, 'purpose' => 'reset_password'])->assertAccepted();
        $this->postJson('/api/v1/auth/password/reset', [
            'phone' => self::PHONE,
            'code' => $this->sms->lastCodeFor(self::PHONE),
            'password' => 'a-new-password',
        ])->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->login(password: 'a-new-password')->assertOk();
    }

    public function test_sign_up_in_steps_confirms_the_code_before_asking_for_name_and_password(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();
        $code = (string) $this->sms->lastCodeFor(self::PHONE);

        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '0803 123 4567', 'purpose' => 'register', 'code' => $code === '000000' ? '111111' : '000000'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid');

        $pass = $this->postJson('/api/v1/auth/otp/verify', ['phone' => '0803 123 4567', 'purpose' => 'register', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.expires_in', 1800)
            ->json('data.registration_token');

        // The code itself is used up: the pass is what finishes sign-up, minutes later if need be.
        $this->travel(10)->minutes();
        $registration = ['registration_token' => $pass, 'code' => null] + $this->registration(null);
        $this->postJson('/api/v1/auth/register', $registration)
            ->assertCreated()
            ->assertJsonPath('data.user.first_name', 'Ada');
        $this->assertNotNull(User::firstOrFail()->phone_verified_at);

        // A pass works once.
        $this->postJson('/api/v1/auth/register', ['phone' => '0803 765 4321'] + $registration)
            ->assertStatus(422)
            ->assertJsonPath('code', 'registration_expired');
    }

    public function test_a_last_step_whose_answer_was_lost_can_be_sent_again_without_a_second_account(): void
    {
        $registration = ['registration_token' => $this->confirmedPass(), 'code' => null] + $this->registration(null);

        $this->postJson('/api/v1/auth/register', $registration)->assertCreated();
        // The phone never got that answer (network dropped), so it sends the same thing again.
        $this->postJson('/api/v1/auth/register', $registration)
            ->assertCreated()
            ->assertJsonPath('data.user.phone', self::PHONE);
        $this->assertNotEmpty($this->postJson('/api/v1/auth/register', $registration)->json('data.token'));

        // Someone else holding the pass doesn't get in without the password.
        $this->postJson('/api/v1/auth/register', ['password' => 'another-password'] + $registration)
            ->assertStatus(422)
            ->assertJsonPath('code', 'registration_expired');

        $this->assertDatabaseCount('users', 1);
    }

    public function test_a_sign_up_abandoned_after_the_code_starts_again_cleanly_later(): void
    {
        $oldPass = $this->confirmedPass();

        // Name and password never sent. Next day the old pass has expired...
        $this->travel(1)->days();
        $this->postJson('/api/v1/auth/register', ['registration_token' => $oldPass, 'code' => null] + $this->registration(null))
            ->assertStatus(422)
            ->assertJsonPath('code', 'registration_expired');
        $this->assertDatabaseCount('users', 0);

        // ...so they start again: a new code, a new pass, one account.
        $this->postJson('/api/v1/auth/register', ['registration_token' => $this->confirmedPass(), 'code' => null] + $this->registration(null))
            ->assertCreated();
        $this->assertDatabaseCount('users', 1);

        // Signing up again with the same phone later can't make a second account.
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();
        $this->assertStringContainsString('already have', $this->sms->sent[array_key_last($this->sms->sent)]['message']);
        $this->assertDatabaseCount('users', 1);
    }

    private function confirmedPass(): string
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();

        return $this->postJson('/api/v1/auth/otp/verify', ['phone' => '0803 123 4567', 'purpose' => 'register', 'code' => $this->sms->lastCodeFor(self::PHONE)])
            ->assertOk()
            ->json('data.registration_token');
    }

    public function test_a_sign_up_pass_only_works_for_its_own_phone(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();
        $pass = $this->postJson('/api/v1/auth/otp/verify', ['phone' => '0803 123 4567', 'purpose' => 'register', 'code' => $this->sms->lastCodeFor(self::PHONE)])
            ->json('data.registration_token');

        $this->postJson('/api/v1/auth/register', ['registration_token' => $pass, 'code' => null, 'phone' => '0803 765 4321'] + $this->registration(null))
            ->assertStatus(422)
            ->assertJsonPath('code', 'registration_expired');
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => self::PHONE, 'purpose' => 'reset_password', 'code' => '123456'])
            ->assertStatus(422)
            ->assertJsonStructure(['fields' => ['purpose']]);
    }

    public function test_the_temporary_bypass_code_works_for_sign_up_and_new_devices_when_switched_on(): void
    {
        config(['whyme.otp.bypass_code' => '000000']);

        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();
        $this->postJson('/api/v1/auth/register', $this->registration('000000'))->assertCreated();

        $this->login(deviceId: 'device-ios-0002')->assertStatus(202);
        $this->login(deviceId: 'device-ios-0002', code: '000000')->assertOk();

        // The real SMS code keeps working alongside it (after the resend wait).
        $this->travel(61)->seconds();
        $this->login(deviceId: 'device-web-0003')->assertStatus(202);
        $this->login(deviceId: 'device-web-0003', code: $this->sms->lastCodeFor(self::PHONE))->assertOk();
    }

    public function test_the_bypass_code_needs_a_requested_code_and_never_resets_a_password(): void
    {
        config(['whyme.otp.bypass_code' => '000000']);

        // Nothing requested yet: there is no code to stand in for.
        $this->postJson('/api/v1/auth/register', $this->registration('000000'))
            ->assertStatus(422)
            ->assertJsonPath('code', 'otp_expired');

        $this->register()->assertCreated();
        $this->postJson('/api/v1/auth/otp', ['phone' => self::PHONE, 'purpose' => 'reset_password'])->assertAccepted();
        $this->postJson('/api/v1/auth/password/reset', ['phone' => self::PHONE, 'code' => '000000', 'password' => 'taken-over'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid');
    }

    public function test_the_bypass_code_is_refused_when_switched_off(): void
    {
        config(['whyme.otp.bypass_code' => null]);
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();
        $wrong = $this->sms->lastCodeFor(self::PHONE) === '000000' ? '111111' : '000000';

        $this->postJson('/api/v1/auth/register', $this->registration($wrong))
            ->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid');
    }

    public function test_the_bypass_code_never_works_in_production_even_if_left_in_the_env(): void
    {
        config(['whyme.otp.bypass_code' => '000000']);
        $this->app['env'] = 'production';
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();
        $this->assertNotSame('000000', $this->sms->lastCodeFor(self::PHONE));

        $this->postJson('/api/v1/auth/register', $this->registration('000000'))
            ->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid');
    }

    public function test_with_the_bypass_on_sign_up_continues_even_when_the_sms_fails(): void
    {
        config(['whyme.otp.bypass_code' => '000000']);
        $this->app->instance(SmsGateway::class, new class implements SmsGateway
        {
            public function send(string $toE164, string $message): void
            {
                throw new SmsDeliveryFailed('Sender ID not approved');
            }
        });

        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();
        $this->postJson('/api/v1/auth/register', $this->registration('000000'))->assertCreated();
    }

    public function test_sign_out_revokes_the_device_token(): void
    {
        $token = $this->register()->json('data.token');

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_suspended_account_cannot_sign_in(): void
    {
        User::factory()->suspended()->create(['phone' => self::PHONE]);

        $this->login(password: 'password')
            ->assertForbidden()
            ->assertJsonPath('code', 'account_suspended');
    }

    private function register(): TestResponse
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();

        return $this->postJson('/api/v1/auth/register', $this->registration($this->sms->lastCodeFor(self::PHONE)));
    }

    /**
     * @return array<string, mixed>
     */
    private function registration(?string $code): array
    {
        return [
            'first_name' => 'Ada',
            'last_name' => 'Obi',
            'phone' => '0803 123 4567',
            'password' => 'secret-pass',
            'accept_terms' => true,
            'code' => $code,
            'device' => ['id' => 'device-android-0001', 'platform' => 'android', 'app_version' => '1.0.0'],
        ];
    }

    private function login(string $password = 'secret-pass', string $deviceId = 'device-android-0001', ?string $code = null): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', array_filter([
            'phone' => self::PHONE,
            'password' => $password,
            'code' => $code,
            'device' => ['id' => $deviceId, 'platform' => 'android'],
        ]));
    }
}
