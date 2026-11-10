<?php

namespace Tests\Feature\Catalogue;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\OldSlug;
use App\Modules\Catalogue\Models\Profile;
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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Readable public addresses (owner's decision, 10 Nov 2026): /listings/{slug} and /p/{slug},
 * made from the name. Duplicates get -2, -3…; a renamed record keeps its old slug as a
 * redirect, and links made with the old IDs still find it.
 */
class SlugAddressTest extends TestCase
{
    use RefreshDatabase;

    private Category $phones;

    private Location $warri;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, FeatureFlagSeeder::class, SettingSeeder::class]);
        app(Features::class)->set('listings_require_review', false);
        $this->phones = Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']]);
        $this->warri = Location::where('slug', 'warri-south')->firstOrFail();
        $this->seller = User::factory()->create();
        UserCapability::create([
            'user_id' => $this->seller->id, 'capability' => 'vendor', 'status' => 'active',
            'verification_state' => 'unverified', 'activated_at' => now(),
        ]);
    }

    public function test_a_listing_is_found_by_its_slug_and_same_titles_get_numbers(): void
    {
        $first = $this->listing('Infinix Hot 40i (128GB) – Brand New!');
        $second = $this->listing('Infinix Hot 40i 128GB brand new');
        $third = $this->listing('Infinix Hot 40i 128GB Brand New');

        $this->assertSame('infinix-hot-40i-128gb-brand-new', $first->slug);
        $this->assertSame('infinix-hot-40i-128gb-brand-new-2', $second->slug);
        $this->assertSame('infinix-hot-40i-128gb-brand-new-3', $third->slug);

        $this->getJson('/api/v1/listings/infinix-hot-40i-128gb-brand-new-2')->assertOk()
            ->assertJsonPath('data.id', $second->id)
            ->assertJsonPath('data.slug', 'infinix-hot-40i-128gb-brand-new-2');
        // Links made before slugs, with the ID, still work and say where the listing lives now.
        $this->getJson("/api/v1/listings/{$first->id}")->assertOk()->assertJsonPath('data.slug', $first->slug);
        $this->getJson('/api/v1/listings/'.strtoupper($first->id))->assertOk()->assertJsonPath('data.id', $first->id);
        $this->getJson('/api/v1/listings/no-such-phone')->assertNotFound();

        // A name with no usable letters still gets an address.
        $this->assertSame('item', $this->listing('!!!')->slug);
    }

    public function test_renaming_moves_the_address_and_the_old_one_keeps_working(): void
    {
        $listing = $this->listing('Tecno Spark 20');
        Sanctum::actingAs($this->seller->fresh());

        $this->patchJson("/api/v1/me/listings/{$listing->id}", ['version' => $listing->version, 'title' => 'Tecno Spark 20 Pro'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'tecno-spark-20-pro');

        // Shared links with the old address find the listing, which says its new address.
        $this->getJson('/api/v1/listings/tecno-spark-20')->assertOk()
            ->assertJsonPath('data.id', $listing->id)
            ->assertJsonPath('data.slug', 'tecno-spark-20-pro');

        // The old address is never given to someone else.
        $this->assertSame('tecno-spark-20-2', $this->listing('Tecno Spark 20')->slug);

        // Renamed back: the original address is current again, not a redirect.
        $fresh = $listing->fresh();
        $this->patchJson("/api/v1/me/listings/{$listing->id}", ['version' => $fresh->version, 'title' => 'Tecno Spark 20'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'tecno-spark-20');
        $this->assertFalse(OldSlug::where('slug', 'tecno-spark-20')->exists());
        $this->assertTrue(OldSlug::where('slug', 'tecno-spark-20-pro')->where('target_id', $listing->id)->exists());
    }

    public function test_drafts_and_hidden_listings_are_not_found(): void
    {
        $draft = $this->listing('Samsung A15', published: false);

        $this->getJson("/api/v1/listings/{$draft->slug}")->assertNotFound();
        $this->getJson("/api/v1/listings/{$draft->id}")->assertNotFound();
    }

    public function test_seller_pages_have_their_own_addresses(): void
    {
        $page = $this->profile('Ada Phones & Accessories');
        $this->assertSame('ada-phones-accessories', $page->slug);

        $this->getJson('/api/v1/profiles/ada-phones-accessories')->assertOk()->assertJsonPath('data.id', $page->id)->assertJsonPath('data.slug', $page->slug);
        $this->getJson("/api/v1/profiles/{$page->id}")->assertOk()->assertJsonPath('data.slug', $page->slug);
        $this->getJson('/api/v1/profiles/ada-phones-accessories/listings')->assertOk();

        $page->update(['display_name' => 'Ada Gadgets']);
        $this->assertSame('ada-gadgets', $page->fresh()->slug);
        $this->getJson('/api/v1/profiles/ada-phones-accessories')->assertOk()->assertJsonPath('data.slug', 'ada-gadgets');
    }

    public function test_the_sitemap_lists_only_published_addresses(): void
    {
        $this->listing('Infinix Hot 40i');
        $this->listing('Draft phone', published: false);
        $this->profile('Ada Phones');

        $this->getJson('/api/v1/sitemap')->assertOk()
            ->assertJsonCount(1, 'data.listings')
            ->assertJsonPath('data.listings.0.slug', 'infinix-hot-40i')
            ->assertJsonPath('data.profiles.0.slug', 'ada-phones');
    }

    private function listing(string $title, bool $published = true): Listing
    {
        $listing = new Listing([
            'seller_id' => $this->seller->id, 'kind' => 'product', 'category_id' => $this->phones->id,
            'location_id' => $this->warri->id, 'title' => $title, 'description' => 'Brand new, sealed box.',
            'price_kobo' => 15_000_000, 'quantity' => 3, 'fulfilment' => ['pickup'],
        ]);
        $listing->status = $published ? 'published' : 'draft';
        $listing->published_at = $published ? now() : null;
        $listing->save();

        return $listing;
    }

    private function profile(string $name): Profile
    {
        $profile = new Profile;
        $profile->forceFill([
            'user_id' => $this->seller->id, 'kind' => 'business', 'display_name' => $name,
            'category_id' => $this->phones->id, 'location_id' => $this->warri->id,
            'about' => 'Phones and accessories in Warri.', 'status' => 'published', 'published_at' => now(),
        ])->save();

        return $profile;
    }
}
