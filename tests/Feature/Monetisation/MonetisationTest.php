<?php

namespace Tests\Feature\Monetisation;

use App\Modules\Catalogue\Actions\ModerateListing;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Ledger\Services\Balances;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Monetisation\Models\FeaturedPlacement;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Platform\Services\Features;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 4 Monetisation feature tests (MON01–MON07, PAY03, PAY09, JOB05–JOB06, AT12, AT43–AT46, AT48).
 */
class MonetisationTest extends TestCase
{
    use RefreshDatabase;

    private Category $productCategory;

    private Category $jobCategory;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            LanguageSeeder::class,
            FeatureFlagSeeder::class,
            SettingSeeder::class,
            StaffRolesSeeder::class,
            TaxonomySeeder::class,
            DraftTermsSeeder::class,
        ]);

        config(['whyme.payments.paystack.secret_key' => 'sk_test_phpunit']);
        $this->productCategory = Category::where('type', 'product')->firstOrFail();
        $this->jobCategory = Category::where('type', 'job')->firstOrFail();
        $this->location = Location::where('slug', 'warri-south')->firstOrFail();
    }

    public function test_pro_plan_purchase_raises_listing_cap_and_posts_subscription_revenue_to_ledger(): void
    {
        app(Features::class)->set('listings_require_review', false);
        $vendor = $this->userWithCapabilities([Capability::Vendor]);
        Sanctum::actingAs($vendor);

        // Publish 5 products on Basic (the default cap).
        $listingIds = [];
        for ($i = 1; $i <= 5; $i++) {
            $listingIds[] = $this->createAndPublishProduct($vendor, "Basic Product {$i}");
        }

        // 6th product draft cannot be published on Basic.
        $sixth = $this->postJson('/api/v1/me/listings', [
            'kind' => 'product',
            'category_id' => $this->productCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Sixth Product Above Basic Cap',
            'description' => 'Brand new item in Warri South ready for pickup.',
            'price_kobo' => 150_000,
            'fulfilment' => ['pickup'],
        ], $this->idempotency())->assertCreated();

        $this->postJson("/api/v1/me/listings/{$sixth->json('data.id')}/submit", [
            'version' => 1,
        ], $this->idempotency())
            ->assertStatus(422)
            ->assertJsonPath('code', 'listing_limit_reached');

        // Purchase Vendor Pro (30 days, ₦5,000 = 500,000 kobo).
        $this->fakePaystackSuccess(500_000, 7_500);

        $purchaseResp = $this->postJson('/api/v1/me/billing/purchases', [
            'sku' => 'vendor_pro_30d',
            'expected_price_kobo' => 500_000,
        ], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.purchase.sku', 'vendor_pro_30d')
            ->assertJsonPath('data.purchase.amount_kobo', 500_000);

        $purchaseId = (string) $purchaseResp->json('data.purchase.id');

        $this->postJson("/api/v1/me/billing/purchases/{$purchaseId}/check", [], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.purchase.status', 'paid')
            ->assertJsonPath('data.summary.vendor_plan.tier', 'pro')
            ->assertJsonPath('data.summary.vendor_plan.cap', 50);

        // Ledger: subscription_revenue credited, never customer_funds_held (AT48).
        $balances = app(Balances::class);
        $this->assertSame(-500_000, $balances->balance(Accounts::SUBSCRIPTION_REVENUE));
        $this->assertSame(0, $balances->held());

        // Now the 6th and 7th listings publish cleanly under Pro!
        $this->postJson("/api/v1/me/listings/{$sixth->json('data.id')}/submit", [
            'version' => 1,
        ], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $listingIds[] = (string) $sixth->json('data.id');
        $listingIds[] = $this->createAndPublishProduct($vendor, 'Seventh Product On Pro');
        $this->assertCount(7, $listingIds);
    }

    public function test_pro_plan_expiry_pauses_excess_listings_and_seller_can_choose_which_listings_stay_live(): void
    {
        app(Features::class)->set('listings_require_review', false);
        $vendor = $this->userWithCapabilities([Capability::Vendor]);
        Sanctum::actingAs($vendor);

        Subscription::create([
            'user_id' => $vendor->id,
            'plan' => Subscription::PLAN_VENDOR_PRO,
            'status' => Subscription::STATUS_ACTIVE,
            'term_days' => 30,
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
        ]);

        $ids = [];
        for ($i = 1; $i <= 7; $i++) {
            $ids[] = $this->createAndPublishProduct($vendor, "Pro Product {$i}");
        }

        // Travel past expiry and run the expiry command (MON04, AT44, DEC13).
        $this->travel(31)->days();
        $this->artisan('whyme:monetisation-expire')->assertExitCode(0);

        $publishedCount = Listing::where('seller_id', $vendor->id)->where('status', ListingStatus::Published)->count();
        $pausedCount = Listing::where('seller_id', $vendor->id)
            ->where('status', ListingStatus::Paused)
            ->where('status_reason', 'plan_limit_paused')
            ->count();

        $this->assertSame(5, $publishedCount);
        $this->assertSame(2, $pausedCount);

        // Seller explicitly picks the first 5 listings (including paused ones) to keep live (AT44).
        $chosenFive = array_slice($ids, 0, 5);
        $this->postJson('/api/v1/me/billing/keep-listings', [
            'kind' => 'product',
            'listing_ids' => $chosenFive,
        ], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.cap', 5);

        foreach ($chosenFive as $id) {
            $this->assertSame(ListingStatus::Published, Listing::findOrFail($id)->status);
        }
        foreach (array_slice($ids, 5) as $id) {
            $this->assertSame(ListingStatus::Paused, Listing::findOrFail($id)->status);
        }
    }

    public function test_featured_listing_placement_clock_waits_for_moderation_approval_and_appears_in_sponsored_slot(): void
    {
        app(Features::class)->set('listings_require_review', true);
        $vendor = $this->userWithCapabilities([Capability::Vendor]);
        Sanctum::actingAs($vendor);

        $created = $this->postJson('/api/v1/me/listings', [
            'kind' => 'product',
            'category_id' => $this->productCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Solar AC Inverter 5kVA Warri',
            'description' => 'Pure sine wave hybrid inverter available in Warri South.',
            'price_kobo' => 45_000_000,
            'fulfilment' => ['pickup'],
        ], $this->idempotency())->assertCreated();

        $listingId = (string) $created->json('data.id');

        $this->postJson("/api/v1/me/listings/{$listingId}/submit", [
            'version' => 1,
        ], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_review');

        // Purchase 7-day Featured Placement (₦1,500 = 150,000 kobo) while listing is still pending_review (AT45).
        $this->fakePaystackSuccess(150_000, 2_250);

        $purchase = $this->postJson('/api/v1/me/billing/purchases', [
            'sku' => 'featured_listing_7d',
            'listing_id' => $listingId,
        ], $this->idempotency())->assertOk();

        $purchaseId = (string) $purchase->json('data.purchase.id');

        $this->postJson("/api/v1/me/billing/purchases/{$purchaseId}/check", [], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.purchase.status', 'paid');

        $placement = FeaturedPlacement::where('listing_id', $listingId)->firstOrFail();
        $this->assertSame(FeaturedPlacement::STATUS_PENDING_APPROVAL, $placement->status);
        $this->assertNull($placement->starts_at);
        $this->assertNull($placement->ends_at);
        $this->assertSame(-150_000, app(Balances::class)->balance(Accounts::FEATURED_REVENUE));

        // 2 days pass before moderator approves: paid time is NOT lost!
        $this->travel(2)->days();

        $moderator = Admin::create(['name' => 'Mod', 'email' => 'mod@whyme.test', 'password' => 'password']);
        $moderator->assignRole('moderator');
        app(ModerateListing::class)->approve(Listing::findOrFail($listingId), $moderator);

        $placement->refresh();
        $listing = Listing::findOrFail($listingId);
        $this->assertSame(FeaturedPlacement::STATUS_ACTIVE, $placement->status);
        $this->assertNotNull($placement->starts_at);
        $this->assertNotNull($placement->ends_at);
        $this->assertTrue($listing->isFeatured());
        $this->assertEqualsWithDelta(7 * 86400, $placement->starts_at->diffInSeconds($placement->ends_at), 5);

        // Browse featured filter and search Sponsored slot both return the featured listing (MON05, UX04).
        $this->getJson('/api/v1/listings?featured=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $listingId)
            ->assertJsonPath('data.0.is_featured', true);

        $this->getJson('/api/v1/search/listings?q=ac')
            ->assertOk()
            ->assertJsonPath('sponsored.0.id', $listingId)
            ->assertJsonPath('sponsored.0.is_featured', true);
    }

    public function test_paid_and_featured_job_post_credits_and_price_mismatch_guard(): void
    {
        app(Features::class)->set('vacancies_require_review', false);
        $employer = $this->userWithCapabilities([Capability::Employer]);
        Sanctum::actingAs($employer);

        // 1. Android surface is blocked from purchasing digital features (PAY03).
        $this->postJson('/api/v1/me/billing/purchases', [
            'sku' => 'job_standard_30d',
        ], [...$this->idempotency(), 'X-Platform' => 'android'])
            ->assertForbidden()
            ->assertJsonPath('code', 'billing_surface_not_allowed');

        // 2. Price mismatch blocks checkout (MON06, PAY09, AT46).
        $this->postJson('/api/v1/me/billing/purchases', [
            'sku' => 'job_featured_30d',
            'expected_price_kobo' => 199_900,
        ], $this->idempotency())
            ->assertStatus(409)
            ->assertJsonPath('code', 'price_mismatch');

        // 3. Publish first free job (JOB05).
        $firstJob = $this->createDraftVacancy($employer, 'Warehouse Supervisor Warri');
        $this->postJson("/api/v1/me/vacancies/{$firstJob}/submit", ['version' => 1], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.is_featured', false);

        // 4. Second job is refused without a paid credit (AT12).
        $secondJob = $this->createDraftVacancy($employer, 'Dispatch Rider Effurun');
        $this->postJson("/api/v1/me/vacancies/{$secondJob}/submit", ['version' => 1], $this->idempotency())
            ->assertStatus(422)
            ->assertJsonPath('code', 'job_entitlement_required');

        // 5. Employer buys a Featured Job Post credit (₦2,800 = 280,000 kobo total, DEC10).
        $this->fakePaystackSuccess(280_000, 4_200);

        $purchase = $this->postJson('/api/v1/me/billing/purchases', [
            'sku' => 'job_featured_30d',
            'expected_price_kobo' => 280_000,
        ], $this->idempotency())->assertOk();

        $purchaseId = (string) $purchase->json('data.purchase.id');

        $this->postJson("/api/v1/me/billing/purchases/{$purchaseId}/check", [], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.purchase.status', 'paid')
            ->assertJsonPath('data.summary.jobs.featured_credits_available', 1);

        $this->assertSame(-280_000, app(Balances::class)->balance(Accounts::JOB_POST_REVENUE));

        // 6. Employer publishes the second vacancy using the Featured credit!
        $this->postJson("/api/v1/me/vacancies/{$secondJob}/submit", [
            'version' => 1,
            'prefer_featured' => true,
        ], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.is_featured', true);

        // Featured vacancy appears first on the public job board.
        $this->getJson('/api/v1/jobs')
            ->assertOk()
            ->assertJsonPath('data.0.id', $secondJob)
            ->assertJsonPath('data.0.is_featured', true);
    }

    /**
     * @param  list<Capability>  $capabilities
     */
    private function userWithCapabilities(array $capabilities): User
    {
        $user = User::factory()->create(['phone_verified_at' => now()]);
        foreach ($capabilities as $capability) {
            UserCapability::create([
                'user_id' => $user->id,
                'capability' => $capability->value,
                'status' => 'active',
                'verification_state' => 'verified',
                'activated_at' => now(),
            ]);
        }

        return $user;
    }

    private function createAndPublishProduct(User $vendor, string $title): string
    {
        $created = $this->postJson('/api/v1/me/listings', [
            'kind' => 'product',
            'category_id' => $this->productCategory->id,
            'location_id' => $this->location->id,
            'title' => $title,
            'description' => 'Quality item available in Warri South for immediate pickup.',
            'price_kobo' => 250_000,
            'fulfilment' => ['pickup'],
        ], $this->idempotency())->assertCreated();

        $id = (string) $created->json('data.id');

        $this->postJson("/api/v1/me/listings/{$id}/submit", [
            'version' => 1,
        ], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        return $id;
    }

    private function createDraftVacancy(User $employer, string $title): string
    {
        $resp = $this->postJson('/api/v1/me/vacancies', [
            'category_id' => $this->jobCategory->id,
            'location_id' => $this->location->id,
            'title' => $title,
            'company_name' => 'Delta Logistics Ltd',
            'employment_type' => 'full_time',
            'description' => 'Full-time role in Warri South with competitive pay and clear duties.',
            'salary_min_kobo' => 8_000_000,
            'salary_max_kobo' => 12_000_000,
            'deadline_at' => now()->addDays(20)->toIso8601String(),
        ], $this->idempotency())->assertCreated();

        return (string) $resp->json('data.id');
    }

    private function fakePaystackSuccess(int $amountKobo, int $feesKobo): void
    {
        Http::fake(function (HttpRequest $request) use ($amountKobo, $feesKobo) {
            if (str_contains($request->url(), '/transaction/initialize')) {
                $ref = (string) ($request->data()['reference'] ?? 'ref_test');

                return Http::response([
                    'status' => true,
                    'data' => [
                        'authorization_url' => 'https://checkout.paystack.com/'.$ref,
                        'access_code' => 'acc_'.$ref,
                        'reference' => $ref,
                    ],
                ]);
            }

            if (str_contains($request->url(), '/transaction/verify/')) {
                $ref = basename(parse_url($request->url(), PHP_URL_PATH) ?: '');

                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => 987654,
                        'status' => 'success',
                        'reference' => $ref,
                        'amount' => $amountKobo,
                        'fees' => $feesKobo,
                        'currency' => 'NGN',
                        'channel' => 'card',
                        'gateway_response' => 'Approved',
                        'paid_at' => now()->toIso8601String(),
                    ],
                ]);
            }

            return Http::response(['status' => false], 404);
        });
    }

    /**
     * @return array<string, string>
     */
    private function idempotency(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid()];
    }
}
