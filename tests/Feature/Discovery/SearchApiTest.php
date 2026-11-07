<?php

namespace Tests\Feature\Discovery;

use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Discovery\Models\SearchMiss;
use App\Modules\Discovery\Models\SearchSynonym;
use App\Modules\Discovery\Services\Synonyms;
use App\Modules\Identity\Models\User;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Tests\TestCase;

/**
 * InnoDB full-text indexes only see committed rows, so these tests commit
 * (DatabaseTruncation) instead of running inside a rolled-back transaction.
 */
class SearchApiTest extends TestCase
{
    use DatabaseTruncation;

    private User $seller;

    private Location $warri;

    private Location $asaba;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, FeatureFlagSeeder::class, SettingSeeder::class]);
        TaxonomySnapshot::forget();
        Synonyms::forget();
        $this->seller = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Stores']);
        $this->warri = Location::where('slug', 'warri-south')->firstOrFail();
        $this->asaba = Location::where('slug', 'oshimili-south')->firstOrFail();
    }

    protected function tearDown(): void
    {
        // Leave nothing committed behind for the transaction-based test classes.
        $this->truncateTablesForAllConnections();
        parent::tearDown();
    }

    public function test_words_match_by_prefix_and_ignore_accents_and_case(): void
    {
        $id = $this->listing('Tecno Spark 20 smartphone', 'Brand new, sealed box.');
        $this->listing('Wooden dining table', 'Six chairs, solid wood.');

        $this->assertSame([$id], $this->ids('SMART'));
        $this->assertSame([$id], $this->ids('tecno spark'));
        // A seller without a business or provider page shows as first name and last initial.
        $this->getJson('/api/v1/search/listings?q=tecno')->assertJsonPath('data.0.seller.name', 'Ada S.');

        $oku = $this->listing('Ọkụ eletrik', 'Ìhè maka ụlọ.');
        $this->assertSame([$oku], $this->ids('oku'));
    }

    public function test_every_word_must_match_and_stopwords_are_ignored(): void
    {
        $phone = $this->listing('Tecno phone for sale', 'Good condition.');
        $this->listing('Samsung phone', 'Like new.');

        $this->assertSame([$phone], $this->ids('tecno phone for the sale'));
    }

    public function test_synonyms_find_listings_that_use_another_word(): void
    {
        SearchSynonym::create(['terms' => ['AC', 'air conditioner', 'Aircon']]);
        $split = $this->listing('LG air conditioner 1.5HP', 'Split unit, inverter.');
        $short = $this->listing('Panasonic AC', 'Window unit, cools fast.');
        $this->listing('Standing fan', 'Three speeds.');

        $this->assertEqualsCanonicalizing([$split, $short], $this->ids('ac'));
        $this->assertEqualsCanonicalizing([$split, $short], $this->ids('air conditioner'));
        // Every word still has to match: no listing here mentions repairs.
        $this->assertSame([], $this->ids('aircon repair'));
    }

    public function test_short_words_match_whole_words_only(): void
    {
        $tv = $this->listing('Hisense TV 43 inch', 'Smart television.');
        $this->listing('Office chair', 'TVet-certified carpenter made this.');

        $this->assertSame([$tv], $this->ids('tv'));
    }

    public function test_category_and_area_names_are_searchable(): void
    {
        $plumber = Category::where('slug', 'plumber')->firstOrFail();
        $id = $this->listing('Leak fixing', 'Fast, tidy work with guarantee.', kind: 'service', category: $plumber);

        $this->assertSame([$id], $this->ids('plumber warri'));
        $this->assertSame([], $this->ids('plumber asaba'));
    }

    public function test_only_published_listings_are_found(): void
    {
        $this->listing('Tecno Spark 20', 'Brand new.', status: ListingStatus::PendingReview);
        $this->listing('Tecno Camon 30', 'Brand new.', status: ListingStatus::Hidden);
        $published = $this->listing('Tecno Pop 8', 'Brand new.');

        $this->assertSame([$published], $this->ids('tecno'));
    }

    public function test_filters_apply_and_an_lga_includes_its_areas(): void
    {
        $area = Location::create([
            'parent_id' => $this->warri->id, 'type' => 'area', 'name' => 'Okumagba', 'slug' => 'okumagba',
        ]);
        TaxonomySnapshot::forget();
        $inArea = $this->listing('Infinix Hot 40', 'Sealed.', location: $area);
        $this->listing('Infinix Hot 30', 'Used.', location: $this->asaba);

        $this->assertSame([$inArea], $this->ids('infinix', ['location_id' => $this->warri->id]));
        $this->assertCount(2, $this->ids('infinix'));
        $this->assertSame([], $this->ids('infinix', ['min_price' => 60_000_00]));
    }

    public function test_more_relevant_listings_come_first(): void
    {
        $weak = $this->listing('Phone case', 'Fits most phones, including Samsung.');
        $strong = $this->listing('Samsung Galaxy A15', 'Samsung phone, Samsung charger, Samsung box.');

        $this->assertSame([$strong, $weak], $this->ids('samsung'));
    }

    public function test_searches_that_find_nothing_are_counted_without_contact_details(): void
    {
        $this->getJson('/api/v1/search/listings?q=Okada+spare+parts&kind=product')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/search/listings?q=okada%20SPARE%20parts&kind=product')->assertOk();
        $this->getJson('/api/v1/search/listings?q=08031234567')->assertOk();

        $miss = SearchMiss::sole();
        $this->assertSame(['okada spare parts', 'product', 2], [$miss->query, $miss->kind, $miss->misses]);
    }

    public function test_matching_categories_are_suggested(): void
    {
        $this->getJson('/api/v1/search/listings?q=plumb&kind=service')
            ->assertOk()
            ->assertJsonPath('categories.0.slug', 'plumber');
    }

    public function test_results_page_with_links_next_and_a_page_limit(): void
    {
        foreach (range(1, 21) as $n) {
            $this->listing("Tecno phone {$n}", 'Brand new.');
        }

        $first = $this->getJson('/api/v1/search/listings?q=tecno')->assertOk()->assertJsonCount(20, 'data');
        $this->getJson($first->json('links.next'))->assertOk()->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/search/listings?q=tecno&page=26')->assertStatus(422);
        $this->getJson('/api/v1/search/listings?q=a')->assertStatus(422);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    public function test_profiles_are_found_by_trade_and_area(): void
    {
        $electrician = Category::where('slug', 'electrician')->firstOrFail();
        $profile = new Profile([
            'user_id' => $this->seller->id, 'kind' => 'provider', 'display_name' => 'Emeka Power Works',
            'category_id' => $electrician->id, 'location_id' => $this->warri->id,
            'about' => 'Wiring, inverters and fault finding.',
        ]);
        $profile->status = 'published';
        $profile->published_at = now();
        $profile->refreshSearchText();
        $profile->save();

        $this->getJson('/api/v1/search/profiles?q=electrician+warri&kind=provider')
            ->assertOk()
            ->assertJsonPath('data.0.id', $profile->id)
            ->assertJsonPath('categories.0.slug', 'electrician');
        $this->getJson('/api/v1/search/profiles?q=inverter')->assertOk()->assertJsonPath('data.0.id', $profile->id);
        $this->getJson('/api/v1/search/profiles?q=electrician&kind=business')->assertOk()->assertJsonCount(0, 'data');
    }

    private function ids(string $q, array $filters = []): array
    {
        return $this->getJson('/api/v1/search/listings?'.http_build_query(['q' => $q, ...$filters]))
            ->assertOk()
            ->json('data.*.id');
    }

    private function listing(
        string $title,
        string $description,
        string $kind = 'product',
        ?Category $category = null,
        ?Location $location = null,
        ListingStatus $status = ListingStatus::Published,
    ): string {
        $category ??= Category::firstOrCreate(
            ['type' => 'product', 'slug' => 'phones-and-gadgets'],
            ['name' => ['en' => 'Gadgets']],
        );

        $listing = new Listing([
            'seller_id' => $this->seller->id, 'kind' => $kind, 'category_id' => $category->id,
            'location_id' => ($location ?? $this->warri)->id, 'title' => $title, 'description' => $description,
            'price_kobo' => 50_000_00, 'fulfilment' => ['pickup'],
        ]);
        $listing->status = $status;
        $listing->published_at = now();
        $listing->refreshSearchText();
        $listing->save();

        return $listing->id;
    }
}
