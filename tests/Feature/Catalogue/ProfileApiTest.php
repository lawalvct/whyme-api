<?php

namespace Tests\Feature\Catalogue;

use App\Modules\Catalogue\Actions\ModerateProfile;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Platform\Services\Features;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileApiTest extends TestCase
{
    use RefreshDatabase;

    private Category $electrician;

    private Category $phones;

    private Location $warri;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, FeatureFlagSeeder::class, SettingSeeder::class]);
        Storage::fake('media_private');
        Storage::fake('media_public');
        TaxonomySnapshot::forget();
        $this->electrician = Category::where('slug', 'electrician')->firstOrFail();
        $this->phones = Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']]);
        $this->warri = Location::where('slug', 'warri-south')->firstOrFail();
        $this->owner = $this->signIn(['provider', 'vendor']);
    }

    public function test_a_provider_saves_a_draft_and_edits_it_with_the_version(): void
    {
        $this->save('provider')
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.rate_note', 'From ₦5,000 per visit');

        $this->save('provider', ['display_name' => 'Emeka Power Works', 'version' => 1])
            ->assertOk()
            ->assertJsonPath('data.display_name', 'Emeka Power Works')
            ->assertJsonPath('data.version', 2);

        // A stale offline save gets the current record back instead of overwriting it.
        $this->save('provider', ['display_name' => 'Old name', 'version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'conflict')
            ->assertJsonPath('data.display_name', 'Emeka Power Works');

        $this->getJson('/api/v1/profiles')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_each_kind_needs_its_capability_and_matching_category(): void
    {
        $this->signIn(['vendor']);
        $this->save('provider')->assertForbidden()->assertJsonPath('code', 'capability_required');

        $this->save('business', ['category_id' => $this->electrician->id])
            ->assertStatus(422)
            ->assertJsonStructure(['fields' => ['category_id']]);
    }

    public function test_fields_of_the_other_kind_are_ignored(): void
    {
        $this->save('business', [
            'category_id' => $this->phones->id,
            'display_name' => 'Ada Phones',
            'opening_hours' => ['mon' => [['open' => '08:00', 'close' => '18:00']], 'sun' => []],
        ])
            ->assertCreated()
            ->assertJsonPath('data.rate_note', null)
            ->assertJsonPath('data.years_experience', null)
            ->assertJsonPath('data.opening_hours.mon.0.close', '18:00');

        $this->save('business', ['opening_hours' => ['someday' => []], 'category_id' => $this->phones->id, 'version' => 1])
            ->assertStatus(422);
    }

    public function test_publishing_needs_a_description_and_a_moderator(): void
    {
        $profile = $this->save('provider', ['about' => 'Short'])->json('data');

        $this->submit('provider', $profile['version'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'profile_incomplete');

        $profile = $this->save('provider', ['version' => 1])->json('data');
        $this->submit('provider', $profile['version'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_review');
        $this->getJson("/api/v1/profiles/{$profile['id']}")->assertNotFound();

        app(ModerateProfile::class)->approve(Profile::findOrFail($profile['id']), $this->moderator());

        $public = $this->getJson("/api/v1/profiles/{$profile['id']}")
            ->assertOk()
            ->assertJsonPath('data.display_name', 'Emeka Electricals')
            ->assertJsonPath('data.slug', 'emeka-electricals')
            ->assertJsonPath('data.verified', false)
            ->assertJsonPath('data.category.slug', 'electrician')
            ->json('data');

        $this->assertArrayNotHasKey('phone', $public);
        $this->assertArrayNotHasKey('status', $public);
    }

    public function test_a_profile_in_review_cannot_be_changed_or_sent_again(): void
    {
        $profile = $this->save('provider')->json('data');
        $this->submit('provider', $profile['version'])->assertOk()->assertJsonPath('data.status', 'pending_review');
        $version = Profile::findOrFail($profile['id'])->version;

        $this->save('provider', ['display_name' => 'Emeka Power Works', 'version' => $version])
            ->assertStatus(409)
            ->assertJsonPath('code', 'in_review')
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.display_name', 'Emeka Electricals');
        $this->submit('provider', $version)->assertStatus(409)->assertJsonPath('code', 'invalid_transition');

        app(ModerateProfile::class)->approve(Profile::findOrFail($profile['id']), $this->moderator());
        $this->save('provider', ['display_name' => 'Emeka Power Works', 'version' => Profile::findOrFail($profile['id'])->version])->assertOk();
    }

    public function test_contact_details_are_refused_on_submit(): void
    {
        $profile = $this->save('provider', ['about' => 'Wiring and repairs. Call 0803 123 4567 any time of day.'])->json('data');

        $this->submit('provider', $profile['version'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked')
            ->assertJsonStructure(['fields' => ['about']]);
    }

    public function test_images_go_public_only_after_a_moderator_has_seen_them(): void
    {
        app(Features::class)->set('profiles_require_review', false);
        $logo = $this->photo();
        $work = $this->photo();

        $profile = $this->save('provider', ['logo_id' => $logo, 'photo_ids' => [$work]])
            ->assertCreated()
            ->assertJsonPath('data.logo.id', $logo)
            ->assertJsonPath('data.photos.0.id', $work)
            ->json('data');
        $this->get($profile['logo']['urls']['thumb'])->assertOk();

        $this->submit('provider', $profile['version'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.moderation_flags', ['unreviewed_photos']);
        $this->assertSame([], Storage::disk('media_public')->allFiles());

        app(ModerateProfile::class)->approve(Profile::findOrFail($profile['id']), $this->moderator());

        $public = $this->getJson("/api/v1/profiles/{$profile['id']}")->assertOk()->json('data');
        $this->assertSame(
            Storage::disk('media_public')->url("profiles/{$profile['id']}/{$logo}/thumb.webp"),
            $public['logo']['thumb'],
        );
        $this->assertCount(6, Storage::disk('media_public')->allFiles("profiles/{$profile['id']}"));

        app(ModerateProfile::class)->hide(Profile::findOrFail($profile['id']), $this->moderator(), 'Phone number on the van');
        $this->assertSame([], Storage::disk('media_public')->allFiles());
        $this->getJson("/api/v1/profiles/{$profile['id']}")->assertNotFound();
    }

    public function test_editing_a_published_profile_sends_it_back_to_review(): void
    {
        $id = $this->publishedProfile();

        $this->save('provider', ['about' => 'Now also installing solar panels and inverters.', 'version' => Profile::findOrFail($id)->version])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_review');
        $this->getJson("/api/v1/profiles/{$id}")->assertNotFound();
    }

    public function test_a_profile_page_lists_only_its_published_offers_of_that_kind(): void
    {
        $id = $this->publishedProfile();
        $service = $this->listing('service', $this->electrician, 'House rewiring', published: true);
        $this->listing('service', $this->electrician, 'Draft offer', published: false);
        $this->listing('product', $this->phones, 'Phone charger', published: true);

        $this->getJson("/api/v1/profiles/{$id}/listings")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $service)
            // Listings link back to the seller's page and carry its name.
            ->assertJsonPath('data.0.seller.profile_id', $id)
            ->assertJsonPath('data.0.seller.name', 'Emeka Electricals')
            ->assertJsonPath('data.0.seller.verified', false);
    }

    public function test_browsing_providers_by_category_and_lga_includes_its_areas(): void
    {
        $area = Location::create(['parent_id' => $this->warri->id, 'type' => 'area', 'name' => 'Okumagba', 'slug' => 'okumagba']);
        TaxonomySnapshot::forget();
        $id = $this->publishedProfile(['location_id' => $area->id]);

        $this->getJson("/api/v1/profiles?kind=provider&category_id={$this->electrician->id}&location_id={$this->warri->id}")
            ->assertOk()
            ->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/profiles?kind=business')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_owner_lists_both_profiles(): void
    {
        $this->save('provider')->assertCreated();
        $this->save('business', ['category_id' => $this->phones->id, 'display_name' => 'Emeka Gadgets'])->assertCreated();

        $this->getJson('/api/v1/me/profiles')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/me/profiles/business')->assertOk()->assertJsonPath('data.display_name', 'Emeka Gadgets');
        $this->getJson('/api/v1/me/profiles/shop')->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function publishedProfile(array $overrides = []): string
    {
        $profile = $this->save('provider', $overrides)->json('data');
        $this->submit('provider', $profile['version'])->assertOk();
        app(ModerateProfile::class)->approve(Profile::findOrFail($profile['id']), $this->moderator());

        return $profile['id'];
    }

    private function listing(string $kind, Category $category, string $title, bool $published): string
    {
        $listing = new Listing([
            'seller_id' => $this->owner->id, 'kind' => $kind, 'category_id' => $category->id,
            'location_id' => $this->warri->id, 'title' => $title, 'description' => 'Good work, fair price.',
            'price_kobo' => 1_000_000, 'fulfilment' => ['pickup'],
        ]);
        $listing->status = $published ? 'published' : 'draft';
        $listing->published_at = $published ? now() : null;
        $listing->save();

        return $listing->id;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function save(string $kind, array $overrides = []): TestResponse
    {
        return $this->putJson("/api/v1/me/profiles/{$kind}", array_merge([
            'display_name' => 'Emeka Electricals',
            'category_id' => $this->electrician->id,
            'location_id' => $this->warri->id,
            'about' => 'House wiring, fault finding and inverter installation. Ten years in Warri.',
            'availability_note' => 'Mon to Sat, 8am to 6pm',
            'service_area_ids' => [$this->warri->id],
            'years_experience' => 10,
            'rate_note' => 'From ₦5,000 per visit',
        ], $overrides));
    }

    private function submit(string $kind, int $version): TestResponse
    {
        return $this->postJson("/api/v1/me/profiles/{$kind}/submit", ['version' => $version]);
    }

    private function photo(): string
    {
        return $this->post('/api/v1/uploads', [
            'purpose' => 'listing_photo',
            'file' => UploadedFile::fake()->image('photo.jpg', 800, 800),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    /**
     * @param  list<string>  $capabilities
     */
    private function signIn(array $capabilities): User
    {
        $user = User::factory()->create();
        foreach ($capabilities as $capability) {
            UserCapability::create([
                'user_id' => $user->id, 'capability' => $capability, 'status' => 'active',
                'verification_state' => 'unverified', 'activated_at' => now(),
            ]);
        }
        $user = $user->fresh();
        Sanctum::actingAs($user);

        return $user;
    }

    private function moderator(): Admin
    {
        return Admin::create(['name' => 'Moderator', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
    }
}
