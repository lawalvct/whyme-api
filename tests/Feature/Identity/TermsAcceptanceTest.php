<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\TermsAcceptance;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\Sms\ArraySmsGateway;
use App\Modules\Identity\Services\Sms\SmsGateway;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Platform terms (ACC07, SAF09, I18N06): ticked at sign-up and recorded with the version; asked
 * again after a newer version is published; a translation published later asks nobody again.
 */
class TermsAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private ArraySmsGateway $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LanguageSeeder::class);
        $this->sms = new ArraySmsGateway;
        $this->app->instance(SmsGateway::class, $this->sms);
        $this->publish('1.0', 'en');
    }

    public function test_signing_up_needs_the_tick_box_and_records_the_version(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();
        $body = $this->registration($this->sms->lastCodeFor('+2348031234567'));

        $this->postJson('/api/v1/auth/register', array_diff_key($body, ['accept_terms' => 0]))
            ->assertUnprocessable()->assertJsonPath('fields.accept_terms.0', fn ($v) => is_string($v));
        $this->postJson('/api/v1/auth/register', ['accept_terms' => false] + $body)->assertUnprocessable();
        $this->assertSame(0, User::count(), 'Nothing is created without the tick.');

        $this->postJson('/api/v1/auth/register', $body)->assertCreated()->assertJsonPath('data.user.pending_terms', []);
        $acceptance = TermsAcceptance::with('termsVersion')->firstOrFail();
        $this->assertSame(['platform', '1.0'], [$acceptance->termsVersion->type, $acceptance->termsVersion->version]);
        $this->assertSame(User::firstOrFail()->id, $acceptance->user_id);
    }

    public function test_a_new_version_asks_people_again_and_accepting_it_is_recorded_once(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // An account that never accepted (made before this existed) is asked too.
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.pending_terms', ['platform']);

        $this->postJson('/api/v1/me/terms/accept', ['type' => 'platform', 'version' => '1.0'])->assertOk()
            ->assertJsonPath('data.pending_terms', []);
        $this->postJson('/api/v1/me/terms/accept', ['type' => 'platform', 'version' => '1.0'])->assertOk();
        $this->assertSame(1, TermsAcceptance::count());

        $this->travel(1)->day();
        $this->publish('1.1', 'en');
        $this->getJson('/api/v1/me')->assertJsonPath('data.pending_terms', ['platform']);

        // Someone who was shown the old text must read the new one first.
        $this->postJson('/api/v1/me/terms/accept', ['type' => 'platform', 'version' => '1.0'])
            ->assertStatus(409)->assertJsonPath('code', 'terms_changed');
        $this->postJson('/api/v1/me/terms/accept', ['type' => 'platform', 'version' => '1.1'])->assertOk()
            ->assertJsonPath('data.pending_terms', []);
        $this->assertSame(['1.0', '1.1'], TermsAcceptance::with('termsVersion')->orderBy('id')->get()->map(fn ($a) => $a->termsVersion->version)->all());

        // Only the platform terms are accepted this way.
        $this->postJson('/api/v1/me/terms/accept', ['type' => 'seller', 'version' => '1.1'])->assertUnprocessable();
    }

    public function test_publishing_a_translation_of_the_same_version_asks_nobody_again(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/me/terms/accept', ['type' => 'platform', 'version' => '1.0'])->assertOk();

        $this->publish('1.0', 'ig');
        $this->getJson('/api/v1/me', ['Accept-Language' => 'ig'])->assertJsonPath('data.pending_terms', []);
        $this->getJson('/api/v1/terms/platform', ['Accept-Language' => 'ig'])->assertOk()->assertJsonPath('data.locale', 'ig');
    }

    public function test_nobody_is_asked_while_no_terms_are_published(): void
    {
        TermsVersion::query()->delete();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.pending_terms', []);
    }

    private function publish(string $version, string $locale): void
    {
        TermsVersion::create([
            'type' => TermsVersion::TYPE_PLATFORM, 'version' => $version, 'locale' => $locale,
            'title' => 'Platform terms', 'body' => "Terms {$version} ({$locale})", 'published_at' => now()->subMinute(),
        ]);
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
            'device' => ['id' => 'device-web-0001', 'platform' => 'web'],
        ];
    }
}
