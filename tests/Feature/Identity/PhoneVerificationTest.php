<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Identity\Services\Sms\ArraySmsGateway;
use App\Modules\Identity\Services\Sms\SmsGateway;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PhoneVerificationTest extends TestCase
{
    use RefreshDatabase;

    private ArraySmsGateway $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, FeatureFlagSeeder::class, SettingSeeder::class]);
        $this->sms = new ArraySmsGateway;
        $this->app->instance(SmsGateway::class, $this->sms);
    }

    public function test_the_seller_centre_needs_a_confirmed_phone(): void
    {
        $user = $this->emailOnlySeller();
        Storage::fake('media_private');

        $this->getJson('/api/v1/me/listings')
            ->assertForbidden()
            ->assertJsonPath('code', 'phone_unverified')
            ->assertJsonPath('phone', '+23480******'.substr($user->phone, -2));
        $this->getJson('/api/v1/me/profiles')->assertForbidden()->assertJsonPath('code', 'phone_unverified');
        $this->postJson('/api/v1/me/capabilities', ['capability' => 'provider'])->assertForbidden()->assertJsonPath('code', 'phone_unverified');
        $this->post('/api/v1/uploads', ['purpose' => 'listing_photo', 'file' => UploadedFile::fake()->image('a.jpg', 800, 800)], ['Accept' => 'application/json'])
            ->assertForbidden();

        // Browsing and their own account still work.
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.phone_verified_at', null);
        $this->getJson('/api/v1/listings')->assertOk();
    }

    public function test_confirming_the_phone_by_sms_opens_the_seller_centre(): void
    {
        $user = $this->emailOnlySeller();

        $this->postJson('/api/v1/me/phone/code')
            ->assertAccepted()
            ->assertJsonPath('data.sent_to', '+23480******'.substr($user->phone, -2));
        $code = $this->sms->lastCodeFor($user->phone);
        $this->assertNotNull($code, 'The code goes by SMS even though the account was confirmed by email.');

        $this->postJson('/api/v1/me/phone/verify', ['code' => $code === '000000' ? '111111' : '000000'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid');

        $this->postJson('/api/v1/me/phone/verify', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);

        $this->assertNotNull($user->fresh()->phone_verified_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.phone_verified']);
        $this->getJson('/api/v1/me/listings')->assertOk();

        $this->postJson('/api/v1/me/phone/code')->assertStatus(409)->assertJsonPath('code', 'phone_already_verified');
    }

    public function test_the_temporary_bypass_code_also_confirms_a_phone(): void
    {
        config(['whyme.otp.bypass_code' => '000000']);
        $this->emailOnlySeller();

        $this->postJson('/api/v1/me/phone/code')->assertAccepted();
        $this->postJson('/api/v1/me/phone/verify', ['code' => '000000'])->assertOk();
        $this->getJson('/api/v1/me/listings')->assertOk();
    }

    public function test_phone_codes_are_only_for_signed_in_users(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'verify_phone'])
            ->assertStatus(422)
            ->assertJsonStructure(['fields' => ['purpose']]);
        $this->postJson('/api/v1/me/phone/code')->assertUnauthorized();
    }

    private function emailOnlySeller(): User
    {
        $user = User::factory()->unverifiedPhone()->create();
        UserCapability::create([
            'user_id' => $user->id, 'capability' => 'vendor', 'status' => 'active',
            'verification_state' => 'unverified', 'activated_at' => now(),
        ]);
        Sanctum::actingAs($user->fresh());

        return $user;
    }
}
