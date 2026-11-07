<?php

namespace Tests\Feature\Catalogue;

use App\Modules\Catalogue\Actions\ModerateListing;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Platform\Services\Features;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ListingApiTest extends TestCase
{
    use RefreshDatabase;

    private Category $phones;

    private Location $warri;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, FeatureFlagSeeder::class, SettingSeeder::class]);
        $this->phones = Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']]);
        $this->warri = Location::where('slug', 'warri-south')->firstOrFail();
    }

    public function test_a_vendor_saves_a_private_draft(): void
    {
        $this->actingAsSeller();

        $id = $this->createProduct()->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

        $this->getJson("/api/v1/listings/{$id}")->assertNotFound();
    }

    public function test_selling_needs_the_vendor_capability(): void
    {
        $this->actingAsSeller([]);

        $this->createProduct()->assertForbidden()->assertJsonPath('code', 'capability_required');
    }

    public function test_offering_services_needs_the_provider_capability(): void
    {
        $this->actingAsSeller(['vendor']);
        $plumber = Category::where('slug', 'plumber')->firstOrFail();

        $this->postJson('/api/v1/me/listings', [
            'kind' => 'service', 'category_id' => $plumber->id, 'location_id' => $this->warri->id,
            'title' => 'Pipe repairs', 'description' => 'Leaks, blockages and new installations.',
        ])->assertForbidden()->assertJsonPath('code', 'capability_required');
    }

    public function test_the_category_must_match_the_listing_kind(): void
    {
        $this->actingAsSeller();
        $plumber = Category::where('slug', 'plumber')->firstOrFail();

        $this->createProduct(['category_id' => $plumber->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['fields' => ['category_id']]);
    }

    public function test_review_is_on_by_default_and_a_moderator_publishes(): void
    {
        $this->actingAsSeller();
        $id = $this->createProduct()->json('data.id');

        $this->submit($id, 1)->assertOk()->assertJsonPath('data.status', 'pending_review')->assertJsonPath('data.version', 2);
        $this->getJson("/api/v1/listings/{$id}")->assertNotFound();

        app(ModerateListing::class)->approve(Listing::findOrFail($id), $this->moderator());

        $this->getJson("/api/v1/listings/{$id}")
            ->assertOk()
            ->assertJsonPath('data.title', 'Tecno Spark 20')
            ->assertJsonPath('data.category.name', 'Phones')
            ->assertJsonPath('data.location.name', 'Warri South')
            ->assertJsonMissingPath('data.seller.phone')
            ->assertJsonMissingPath('data.moderation_flags');
    }

    public function test_a_listing_in_review_cannot_be_changed_or_sent_again(): void
    {
        $this->actingAsSeller();
        $id = $this->createProduct()->json('data.id');
        $this->submit($id, 1)->assertOk()->assertJsonPath('data.status', 'pending_review');

        $this->patchJson("/api/v1/me/listings/{$id}", ['version' => 2, 'title' => 'Tecno Spark 20 Pro'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'in_review')
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.title', 'Tecno Spark 20');
        $this->submit($id, 2)->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
        $this->assertSame(2, Listing::findOrFail($id)->version);

        // Once a moderator has looked at it, the owner can edit again.
        app(ModerateListing::class)->approve(Listing::findOrFail($id), $this->moderator());
        $this->patchJson("/api/v1/me/listings/{$id}", ['version' => Listing::findOrFail($id)->version, 'quantity' => 3])->assertOk();
    }

    public function test_with_review_off_a_clean_listing_publishes_at_once(): void
    {
        app(Features::class)->set('listings_require_review', false);
        $this->actingAsSeller();
        $id = $this->createProduct()->json('data.id');

        $this->submit($id, 1)->assertOk()->assertJsonPath('data.status', 'published');

        $this->getJson('/api/v1/listings?kind=product')->assertOk()->assertJsonPath('data.0.id', $id);
    }

    public function test_contact_details_are_refused_field_by_field(): void
    {
        $this->actingAsSeller();
        $id = $this->createProduct(['description' => 'Brand new. Call me on 0803 123 4567 for a better price.'])->json('data.id');

        $this->submit($id, 1)
            ->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked')
            ->assertJsonStructure(['fields' => ['description'], 'reasons']);

        $this->assertDatabaseHas('listings', ['id' => $id, 'status' => 'draft', 'version' => 1]);
    }

    public function test_risky_text_goes_to_review_even_when_review_is_off(): void
    {
        app(Features::class)->set('listings_require_review', false);
        $this->actingAsSeller();
        $id = $this->createProduct(['description' => 'Brand new, sealed. Chat me on WhatsApp for discount.'])->json('data.id');

        $this->submit($id, 1)
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.moderation_flags', fn (array $flags) => in_array('social_app', $flags, true));
    }

    public function test_the_free_plan_allows_five_active_products_and_pausing_frees_a_slot(): void
    {
        app(Features::class)->set('listings_require_review', false);
        $this->actingAsSeller();

        $ids = [];
        foreach (range(1, 6) as $n) {
            $ids[] = $this->createProduct(['title' => "Phone {$n}"])->json('data.id');
        }
        foreach (array_slice($ids, 0, 5) as $id) {
            $this->submit($id, 1)->assertOk();
        }

        $this->submit($ids[5], 1)
            ->assertStatus(422)
            ->assertJsonPath('code', 'listing_limit_reached')
            ->assertJsonPath('limit', 5);

        $this->postJson("/api/v1/me/listings/{$ids[0]}/pause", ['version' => 2])->assertOk()->assertJsonPath('data.status', 'paused');
        $this->submit($ids[5], 1)->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_a_stale_edit_gets_a_conflict_with_the_current_record(): void
    {
        $this->actingAsSeller();
        $id = $this->createProduct()->json('data.id');
        // Another device edits the draft first.
        $this->patchJson("/api/v1/me/listings/{$id}", ['version' => 1, 'title' => 'Tecno Spark 20, black'])->assertOk();

        $this->patchJson("/api/v1/me/listings/{$id}", ['version' => 1, 'title' => 'Offline edit'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'conflict')
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.title', 'Tecno Spark 20, black');
    }

    public function test_editing_a_published_listing_sends_it_back_to_review(): void
    {
        app(Features::class)->set('listings_require_review', false);
        $this->actingAsSeller();
        $id = $this->createProduct()->json('data.id');
        $this->submit($id, 1)->assertJsonPath('data.status', 'published');

        app(Features::class)->set('listings_require_review', true);

        $this->patchJson("/api/v1/me/listings/{$id}", ['version' => 2, 'title' => 'Tecno Spark 20 Pro'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.version', 3);
    }

    public function test_products_need_a_price_and_a_fulfilment_option_to_publish(): void
    {
        $this->actingAsSeller();
        $id = $this->createProduct(['price_kobo' => null, 'fulfilment' => []])->json('data.id');

        $this->submit($id, 1)
            ->assertStatus(422)
            ->assertJsonPath('code', 'listing_incomplete')
            ->assertJsonStructure(['fields' => ['price_kobo', 'fulfilment']]);
    }

    public function test_another_sellers_listing_is_not_found(): void
    {
        $this->actingAsSeller();
        $id = $this->createProduct()->json('data.id');

        $this->actingAsSeller();
        $this->getJson("/api/v1/me/listings/{$id}")->assertNotFound();
        $this->patchJson("/api/v1/me/listings/{$id}", ['version' => 1, 'title' => 'Mine now'])->assertNotFound();
    }

    public function test_a_removed_listing_disappears_but_leaves_a_tombstone(): void
    {
        app(Features::class)->set('listings_require_review', false);
        $this->actingAsSeller();
        $id = $this->createProduct()->json('data.id');
        $this->submit($id, 1);

        $this->deleteJson("/api/v1/me/listings/{$id}")->assertNoContent();

        $this->getJson("/api/v1/listings/{$id}")->assertNotFound();
        $this->getJson('/api/v1/me/listings')->assertJsonCount(0, 'data');
        $this->assertSoftDeleted('listings', ['id' => $id, 'status' => 'removed']);
    }

    public function test_an_offline_create_sent_twice_returns_the_same_draft(): void
    {
        $this->actingAsSeller();

        $first = $this->createProduct(['client_id' => 'local-draft-001'])->assertCreated();
        $second = $this->createProduct(['client_id' => 'local-draft-001'])->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertDatabaseCount('listings', 1);
    }

    /**
     * @param  list<string>  $capabilities
     */
    private function actingAsSeller(array $capabilities = ['vendor']): User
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProduct(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/v1/me/listings', array_merge([
            'kind' => 'product',
            'category_id' => $this->phones->id,
            'location_id' => $this->warri->id,
            'title' => 'Tecno Spark 20',
            'description' => 'Brand new, sealed box, one year warranty.',
            'price_kobo' => 15_000_000,
            'quantity' => 3,
            'fulfilment' => ['pickup', 'delivery'],
        ], $overrides));
    }

    private function submit(string $id, int $version): TestResponse
    {
        return $this->postJson("/api/v1/me/listings/{$id}/submit", ['version' => $version]);
    }

    private function moderator(): Admin
    {
        return Admin::create(['name' => 'Moderator', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
    }
}
