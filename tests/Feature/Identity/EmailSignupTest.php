<?php

namespace Tests\Feature\Identity;

use App\Filament\Resources\FeatureFlags\Pages\ManageFeatureFlags;
use App\Modules\Identity\Mail\AccountNoticeMail;
use App\Modules\Identity\Mail\OtpCodeMail;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\Sms\ArraySmsGateway;
use App\Modules\Identity\Services\Sms\SmsGateway;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Platform\Models\FeatureFlag;
use App\Modules\Platform\Services\Features;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\StaffRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class EmailSignupTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+2348031234567';

    private const EMAIL = 'ada@example.com';

    private ArraySmsGateway $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, FeatureFlagSeeder::class]);
        $this->sms = new ArraySmsGateway;
        $this->app->instance(SmsGateway::class, $this->sms);
        Mail::fake();
    }

    public function test_the_code_can_go_by_email_and_confirms_that_email(): void
    {
        $this->assertTrue(app(Features::class)->public()['signup_email_otp_enabled']);

        $this->requestByEmail(' Ada@Example.com ')->assertAccepted();

        $this->assertSame([], $this->sms->sent);
        $code = $this->emailedCode(self::EMAIL);

        $this->postJson('/api/v1/auth/register', $this->registration($code))
            ->assertCreated()
            ->assertJsonPath('data.user.phone', self::PHONE)
            ->assertJsonPath('data.user.email', self::EMAIL)
            ->assertJsonPath('data.user.phone_verified_at', null);

        $user = User::firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->phone_verified_at);
    }

    public function test_in_steps_the_pass_remembers_the_email_was_confirmed(): void
    {
        $this->requestByEmail()->assertAccepted();
        $pass = $this->postJson('/api/v1/auth/otp/verify', ['phone' => '0803 123 4567', 'purpose' => 'register', 'code' => $this->emailedCode(self::EMAIL)])
            ->assertOk()
            ->json('data.registration_token');

        $this->postJson('/api/v1/auth/register', ['registration_token' => $pass, 'code' => null] + $this->registration(''))
            ->assertCreated()
            ->assertJsonPath('data.user.email', self::EMAIL)
            ->assertJsonPath('data.user.phone_verified_at', null);
        $this->assertNotNull(User::firstOrFail()->email_verified_at);
    }

    public function test_the_owner_can_switch_email_codes_off(): void
    {
        app(Features::class)->set('signup_email_otp_enabled', false);

        $this->getJson('/api/v1/config')->assertJsonPath('data.features.signup_email_otp_enabled', false);
        $this->requestByEmail()
            ->assertForbidden()
            ->assertJsonPath('code', 'email_otp_disabled');
        Mail::assertNothingSent();
    }

    public function test_a_taken_phone_or_email_gets_a_notice_and_the_same_answer(): void
    {
        User::factory()->create(['phone' => self::PHONE]);
        $this->requestByEmail()->assertAccepted()->assertJsonStructure(['data' => ['expires_in', 'resend_in']]);
        Mail::assertSent(AccountNoticeMail::class, fn (AccountNoticeMail $mail) => $mail->notice === 'already_registered' && $mail->hasTo(self::EMAIL));

        User::factory()->create(['phone' => '+2348039999999', 'email' => 'taken@example.com']);
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 0000', 'purpose' => 'register', 'channel' => 'email', 'email' => 'taken@example.com'])
            ->assertAccepted();
        Mail::assertSent(AccountNoticeMail::class, fn (AccountNoticeMail $mail) => $mail->notice === 'email_in_use');
        Mail::assertNotSent(OtpCodeMail::class);
    }

    public function test_email_is_only_for_sign_up_and_must_be_valid(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => self::PHONE, 'purpose' => 'reset_password', 'channel' => 'email', 'email' => self::EMAIL])
            ->assertStatus(422)
            ->assertJsonStructure(['fields' => ['purpose']]);
        $this->requestByEmail('not-an-email')->assertStatus(422)->assertJsonStructure(['fields' => ['email']]);
        $this->postJson('/api/v1/auth/otp', ['phone' => self::PHONE, 'purpose' => 'register', 'channel' => 'email'])
            ->assertStatus(422)
            ->assertJsonStructure(['fields' => ['email']]);
    }

    public function test_an_account_confirmed_by_email_gets_new_device_codes_by_email(): void
    {
        $this->requestByEmail()->assertAccepted();
        $this->postJson('/api/v1/auth/register', $this->registration($this->emailedCode(self::EMAIL)))->assertCreated();

        $this->login('device-web-0002')
            ->assertStatus(202)
            ->assertJsonPath('data.channel', 'email')
            ->assertJsonPath('data.sent_to', 'a**@example.com');
        $this->assertSame([], $this->sms->sent);

        $this->login('device-web-0002', $this->emailedCode(self::EMAIL, 'new_device'))->assertOk();

        // With email codes switched off, the account falls back to SMS.
        app(Features::class)->set('signup_email_otp_enabled', false);
        $this->travel(61)->seconds();
        $this->login('device-ios-0003')->assertStatus(202)->assertJsonPath('data.channel', 'sms');
        $this->assertNotNull($this->sms->lastCodeFor(self::PHONE));
    }

    public function test_when_the_email_cannot_be_sent_the_app_can_try_again_at_once(): void
    {
        Mail::shouldReceive('to')->andThrow(new TransportException('Connection refused'));

        $this->requestByEmail()
            ->assertStatus(503)
            ->assertJsonPath('code', 'email_unavailable')
            ->assertJsonPath('retryable', true);
        $this->assertDatabaseCount('otp_challenges', 0);
    }

    public function test_the_super_admin_switches_it_off_and_the_change_is_audited(): void
    {
        $this->seed(StaffRolesSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $flag = FeatureFlag::where('key', 'signup_email_otp_enabled')->firstOrFail();

        $this->actingAs($this->admin('moderator'), 'admin')->get('/admin/feature-flags')->assertForbidden();

        // A new staff member in the same browser: start a fresh session.
        $this->flushSession();
        $owner = $this->admin('super-admin');
        $this->actingAs($owner, 'admin')->get('/admin/feature-flags')->assertOk()->assertSee('signup_email_otp_enabled');

        Livewire::test(ManageFeatureFlags::class)->call('updateTableColumnState', 'enabled', (string) $flag->getKey(), false);

        $this->assertFalse(app(Features::class)->enabled('signup_email_otp_enabled'));
        $this->assertTrue(AuditLog::where('action', 'feature_flag.changed')->where('actor_id', $owner->getKey())->exists());
        $this->requestByEmail()->assertForbidden();
    }

    private function requestByEmail(string $email = self::EMAIL): TestResponse
    {
        return $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register', 'channel' => 'email', 'email' => $email]);
    }

    private function emailedCode(string $to, string $purpose = 'register'): string
    {
        $code = null;
        Mail::assertSent(OtpCodeMail::class, function (OtpCodeMail $mail) use ($to, $purpose, &$code) {
            if ($mail->hasTo($to) && $mail->purpose->value === $purpose) {
                $code = $mail->code;
            }

            return $code !== null;
        });

        return (string) $code;
    }

    /**
     * @return array<string, mixed>
     */
    private function registration(string $code): array
    {
        return [
            'first_name' => 'Ada',
            'last_name' => 'Obi',
            'phone' => '0803 123 4567',
            'password' => 'secret-pass',
            'accept_terms' => true,
            'code' => $code,
            'device' => ['id' => 'device-web-0001', 'platform' => 'web'],
        ];
    }

    private function login(string $deviceId, ?string $code = null): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', array_filter([
            'phone' => self::PHONE,
            'password' => 'secret-pass',
            'code' => $code,
            'device' => ['id' => $deviceId, 'platform' => 'android'],
        ]));
    }

    private function admin(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
