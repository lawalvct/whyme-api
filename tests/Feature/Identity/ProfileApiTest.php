<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LanguageSeeder::class);
    }

    public function test_update_with_the_current_version_saves_and_bumps_the_version(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/v1/me', ['version' => 1, 'first_name' => 'Chidi', 'last_name' => 'Okafor', 'locale' => 'ig'])
            ->assertOk()
            ->assertJsonPath('data.first_name', 'Chidi')
            ->assertJsonPath('data.last_name', 'Okafor')
            ->assertJsonPath('data.name', 'Chidi Okafor')
            ->assertJsonPath('data.locale', 'ig')
            ->assertJsonPath('data.version', 2);
    }

    public function test_a_stale_edit_gets_a_conflict_with_the_current_record(): void
    {
        $user = User::factory()->create(['first_name' => 'Name from', 'last_name' => 'the other device']);
        $user->forceFill(['version' => 2])->save();
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/me', ['version' => 1, 'first_name' => 'Stale offline edit'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'conflict')
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.name', 'Name from the other device');
    }

    public function test_only_enabled_languages_can_be_chosen(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/v1/me', ['version' => 1, 'locale' => 'fr'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');
    }

    public function test_seller_capability_needs_the_current_seller_terms(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/me/capabilities', ['capability' => 'vendor'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'terms_required');

        $terms = TermsVersion::create([
            'type' => TermsVersion::TYPE_SELLER, 'version' => '1.0', 'locale' => 'ig',
            'title' => 'Seller terms', 'body' => 'Draft', 'published_at' => now(),
        ]);

        $this->postJson('/api/v1/me/capabilities', ['capability' => 'vendor', 'terms_version_id' => $terms->id])
            ->assertCreated()
            ->assertJsonPath('data.capability', 'vendor')
            ->assertJsonPath('data.verification_state', 'unverified');

        $this->assertDatabaseHas('terms_acceptances', ['terms_version_id' => $terms->id, 'locale' => 'ig']);
    }

    public function test_the_current_terms_are_shown_in_the_readers_language_or_english(): void
    {
        $old = ['type' => TermsVersion::TYPE_SELLER, 'locale' => 'en', 'title' => 'Seller terms', 'body' => 'Old'];
        TermsVersion::create([...$old, 'version' => '1.0', 'published_at' => now()->subMonth()]);
        $current = TermsVersion::create([...$old, 'version' => '1.1', 'body' => 'Current', 'published_at' => now()->subDay()]);
        TermsVersion::create([...$old, 'version' => '2.0', 'body' => 'Not yet', 'published_at' => now()->addWeek()]);

        $this->getJson('/api/v1/terms/seller')
            ->assertOk()
            ->assertJsonPath('data.id', $current->id)
            ->assertJsonPath('data.version', '1.1');

        // No Igbo translation published yet: Igbo readers get the English text.
        $this->getJson('/api/v1/terms/seller', ['Accept-Language' => 'ig'])
            ->assertOk()
            ->assertJsonPath('data.locale', 'en');

        $igbo = TermsVersion::create([...$old, 'version' => '1.1', 'locale' => 'ig', 'body' => 'Igbo', 'published_at' => now()->subDay()]);
        $this->getJson('/api/v1/terms/seller', ['Accept-Language' => 'ig'])->assertJsonPath('data.id', $igbo->id);

        $this->getJson('/api/v1/terms/platform')->assertNotFound();
        $this->getJson('/api/v1/terms/cookies')->assertNotFound();
    }
}
