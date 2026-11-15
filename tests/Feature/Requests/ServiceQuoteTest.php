<?php

namespace Tests\Feature\Requests;

use App\Filament\Resources\ServiceRequests\Pages\ViewServiceRequest;
use App\Filament\Resources\ServiceRequests\RelationManagers\QuotesRelationManager;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Services\Balances;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Platform\Services\Features;
use App\Modules\Requests\Enums\QuoteStatus;
use App\Modules\Requests\Events\ServiceRequestUpdated;
use App\Modules\Requests\Models\Quote;
use App\Modules\Requests\Models\ServiceRequest;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Versioned provider quotes on service requests (ORD05, JRN02, AT07).
 */
class ServiceQuoteTest extends TestCase
{
    use RefreshDatabase;

    private User $provider;

    private User $customer;

    private Category $serviceCategory;

    private Location $location;

    private Listing $serviceListing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            LanguageSeeder::class,
            TaxonomySeeder::class,
            FeatureFlagSeeder::class,
            DraftTermsSeeder::class,
            SettingSeeder::class,
            StaffRolesSeeder::class,
        ]);
        Event::fake([ServiceRequestUpdated::class, OrderUpdated::class]);

        $this->provider = User::factory()->create(['first_name' => 'Chidi', 'last_name' => 'Nwosu']);
        $this->customer = User::factory()->create(['first_name' => 'Amaka', 'last_name' => 'Eze']);
        $this->serviceCategory = Category::create(['type' => 'service', 'slug' => 'plumbing', 'name' => ['en' => 'Plumbing']]);
        $this->location = Location::where('slug', 'warri-south')->firstOrFail();

        $profile = new Profile([
            'user_id' => $this->provider->id,
            'kind' => 'provider',
            'category_id' => $this->serviceCategory->id,
            'location_id' => $this->location->id,
            'display_name' => 'Chidi Master Plumbing',
            'about' => 'Pipe repairs, water heaters and bathroom fittings across Warri.',
        ]);
        $profile->status = 'published';
        $profile->published_at = now();
        $profile->save();

        $this->serviceListing = new Listing([
            'seller_id' => $this->provider->id,
            'kind' => 'service',
            'category_id' => $this->serviceCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Complete bathroom plumbing overhaul',
            'description' => 'Full piping, water heater installation and sanitary fittings.',
            'price_kobo' => 15000000,
        ]);
        $this->serviceListing->status = 'published';
        $this->serviceListing->published_at = now();
        $this->serviceListing->save();
    }

    public function test_provider_can_quote_400k_revise_to_300k_and_customer_accepts_agreed_amount(): void
    {
        // Customer (User A) requests service with budget ₦100,000 to ₦500,000.
        Sanctum::actingAs($this->customer);
        $created = $this->idempotentPost('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'category_id' => $this->serviceCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Replumb two bathrooms in Effurun',
            'description' => 'Need full hot and cold water piping for two bathrooms.',
            'budget_min_kobo' => 10000000, // ₦100,000
            'budget_max_kobo' => 50000000, // ₦500,000
        ])->assertCreated();

        $requestId = $created->json('data.id');
        $version = $created->json('data.version');

        // Provider (User B) sends Quote v1 for ₦400,000 (40,000,000 kobo).
        Sanctum::actingAs($this->provider);
        $quotedV1 = $this->idempotentPost("/api/v1/requests/{$requestId}/quotes", [
            'version' => $version,
            'amount_kobo' => 40000000,
            'scope' => 'Full piping labour and pressure testing for both bathrooms.',
            'estimated_days' => 4,
        ])->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.latest_quote.version', 1)
            ->assertJsonPath('data.latest_quote.amount_kobo', 40000000)
            ->assertJsonPath('data.latest_quote.status', 'sent')
            ->assertJsonPath('data.agreed_amount_kobo', null);

        $quoteV1Id = $quotedV1->json('data.latest_quote.id');
        $version = $quotedV1->json('data.version');

        // Badge counts: now waiting on Customer to review the ₦400,000 quote, not on Provider.
        $this->getJson('/api/v1/me/requests/counts')
            ->assertOk()
            ->assertJsonPath('data.provider', 0);

        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/me/requests/counts')
            ->assertOk()
            ->assertJsonPath('data.customer', 1);

        // Provider cannot start work before Customer accepts the quote.
        Sanctum::actingAs($this->provider);
        $this->idempotentPost("/api/v1/requests/{$requestId}/start", ['version' => $version])
            ->assertStatus(409)
            ->assertJsonPath('code', 'quote_not_accepted');

        // Customer declines Quote v1 asking for ₦300,000.
        Sanctum::actingAs($this->customer);
        $declinedV1 = $this->idempotentPost("/api/v1/requests/{$requestId}/quotes/{$quoteV1Id}/decline", [
            'version' => $version,
            'note' => 'I already bought the pipes, can we do 300k for labour?',
        ])->assertOk()
            ->assertJsonPath('data.latest_quote.status', 'rejected')
            ->assertJsonPath('data.latest_quote.rejection_note', 'I already bought the pipes, can we do 300k for labour?');

        $version = $declinedV1->json('data.version');

        // Provider sends revised Quote v2 for ₦300,000 (30,000,000 kobo).
        Sanctum::actingAs($this->provider);
        $quotedV2 = $this->idempotentPost("/api/v1/requests/{$requestId}/quotes", [
            'version' => $version,
            'amount_kobo' => 30000000,
            'scope' => 'Labour and pressure testing only, using customer-supplied pipes.',
            'estimated_days' => 3,
        ])->assertOk()
            ->assertJsonPath('data.latest_quote.version', 2)
            ->assertJsonPath('data.latest_quote.amount_kobo', 30000000)
            ->assertJsonPath('data.latest_quote.status', 'sent')
            ->assertJsonCount(2, 'data.quotes');

        $quoteV2Id = $quotedV2->json('data.latest_quote.id');
        $version = $quotedV2->json('data.version');

        // Customer accepts Quote v2 (₦300,000): locks in agreed_amount_kobo and agreed_scope.
        Sanctum::actingAs($this->customer);
        $accepted = $this->idempotentPost("/api/v1/requests/{$requestId}/quotes/{$quoteV2Id}/accept", [
            'version' => $version,
        ])->assertOk()
            ->assertJsonPath('data.accepted_quote_id', $quoteV2Id)
            ->assertJsonPath('data.agreed_amount_kobo', 30000000)
            ->assertJsonPath('data.agreed_scope', 'Labour and pressure testing only, using customer-supplied pipes.')
            ->assertJsonPath('data.latest_quote.status', 'accepted');

        // Repeating the accept call is idempotent.
        $this->idempotentPost("/api/v1/requests/{$requestId}/quotes/{$quoteV2Id}/accept", [
            'version' => 999,
        ])->assertOk()
            ->assertJsonPath('data.agreed_amount_kobo', 30000000);

        $version = $accepted->json('data.version');

        // Now Provider can start and complete the work, and Customer confirms completion.
        Sanctum::actingAs($this->provider);
        $started = $this->idempotentPost("/api/v1/requests/{$requestId}/start", ['version' => $version])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.agreed_amount_kobo', 30000000);

        $completed = $this->idempotentPost("/api/v1/requests/{$requestId}/complete", [
            'version' => $started->json('data.version'),
            'note' => 'Both bathrooms piped and tested.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completion_submitted');

        Sanctum::actingAs($this->customer);
        $this->idempotentPost("/api/v1/requests/{$requestId}/confirm", [
            'version' => $completed->json('data.version'),
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.agreed_amount_kobo', 30000000);
    }

    public function test_revising_a_sent_quote_supersedes_v1_and_refuses_accepting_outdated_version(): void
    {
        Sanctum::actingAs($this->customer);
        $created = $this->idempotentPost('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'category_id' => $this->serviceCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Install water heater and mixer tap',
            'description' => 'Mount 30L water heater and connect hot water line.',
            'budget_min_kobo' => 10000000,
            'budget_max_kobo' => 50000000,
        ])->assertCreated();

        $requestId = $created->json('data.id');
        $version = $created->json('data.version');

        Sanctum::actingAs($this->provider);
        $v1 = $this->idempotentPost("/api/v1/requests/{$requestId}/quotes", [
            'version' => $version,
            'amount_kobo' => 40000000,
            'scope' => 'Initial quote with copper fittings.',
        ])->assertOk();

        $quoteV1Id = $v1->json('data.latest_quote.id');

        // Provider sends v2 before Customer acts on v1.
        $v2 = $this->idempotentPost("/api/v1/requests/{$requestId}/quotes", [
            'version' => $v1->json('data.version'),
            'amount_kobo' => 30000000,
            'scope' => 'Revised quote with PPR fittings.',
        ])->assertOk()
            ->assertJsonPath('data.quotes.0.status', 'superseded')
            ->assertJsonPath('data.quotes.0.amount_kobo', 40000000)
            ->assertJsonPath('data.quotes.1.status', 'sent')
            ->assertJsonPath('data.quotes.1.amount_kobo', 30000000);

        $this->assertSame(QuoteStatus::Superseded, Quote::findOrFail($quoteV1Id)->status);

        // Customer tries to accept outdated v1: refused with 409 quote_superseded and latest resource.
        Sanctum::actingAs($this->customer);
        $this->idempotentPost("/api/v1/requests/{$requestId}/quotes/{$quoteV1Id}/accept", [
            'version' => $v2->json('data.version'),
        ])->assertStatus(409)
            ->assertJsonPath('code', 'quote_superseded')
            ->assertJsonPath('data.latest_quote.version', 2);
    }

    public function test_content_guard_blocks_contact_details_in_quote_scope_and_decline_note(): void
    {
        Sanctum::actingAs($this->customer);
        $created = $this->idempotentPost('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'category_id' => $this->serviceCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Kitchen sink drainage fix',
            'description' => 'Kitchen sink drains very slowly and leaks underneath.',
        ])->assertCreated();

        $requestId = $created->json('data.id');
        $version = $created->json('data.version');

        Sanctum::actingAs($this->provider);
        $this->idempotentPost("/api/v1/requests/{$requestId}/quotes", [
            'version' => $version,
            'amount_kobo' => 2500000,
            'scope' => 'Call me on 08031234567 to pay directly.',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked');

        $quoted = $this->idempotentPost("/api/v1/requests/{$requestId}/quotes", [
            'version' => $version,
            'amount_kobo' => 2500000,
            'scope' => 'Unblock drain trap and replace worn rubber seal.',
        ])->assertOk();

        $quoteId = $quoted->json('data.latest_quote.id');

        Sanctum::actingAs($this->customer);
        $this->idempotentPost("/api/v1/requests/{$requestId}/quotes/{$quoteId}/decline", [
            'version' => $quoted->json('data.version'),
            'note' => 'Message me on WhatsApp 08039998888 instead.',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked');
    }

    public function test_staff_can_view_quotes_relation_manager_on_service_request(): void
    {
        Sanctum::actingAs($this->customer);
        $created = $this->idempotentPost('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'category_id' => $this->serviceCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Replace overhead tank float valve',
            'description' => 'Tank overflows whenever the borehole pump is on.',
        ])->assertCreated();

        $requestId = $created->json('data.id');

        Sanctum::actingAs($this->provider);
        $this->idempotentPost("/api/v1/requests/{$requestId}/quotes", [
            'version' => $created->json('data.version'),
            'amount_kobo' => 1800000,
            'scope' => 'Supply and fit heavy-duty brass float valve.',
        ])->assertOk();

        $admin = Admin::create([
            'name' => 'Support Lead',
            'email' => 'support@whyme.test',
            'password' => 'password-12345',
        ]);
        $admin->assignRole('support');

        $record = ServiceRequest::findOrFail($requestId);
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(QuotesRelationManager::class, [
            'ownerRecord' => $record,
            'pageClass' => ViewServiceRequest::class,
        ])->assertOk()
            ->assertSee('Supply and fit heavy-duty brass float valve.');
    }

    public function test_accepted_service_quote_creates_protected_order_holds_escrow_and_becomes_release_eligible_on_confirm(): void
    {
        app(Features::class)->set('protected_checkout_enabled', true);

        Http::preventStrayRequests();
        Http::fake([
            'api.paystack.co/transaction/initialize' => fn (HttpRequest $r) => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/'.strtolower($r['reference']),
                    'access_code' => 'ac_'.strtolower($r['reference']),
                    'reference' => $r['reference'],
                ],
            ]),
            'api.paystack.co/transaction/verify/*' => fn (HttpRequest $r) => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'id' => 77889900,
                    'status' => 'success',
                    'reference' => basename($r->url()),
                    'amount' => 40000000, // ₦400,000 in kobo
                    'fees' => 200000,
                    'currency' => 'NGN',
                    'channel' => 'bank_transfer',
                    'gateway_response' => 'Approved',
                    'paid_at' => now()->toIso8601String(),
                ],
            ]),
        ]);

        // 1. Customer requests service with budget ₦100,000–₦500,000.
        Sanctum::actingAs($this->customer);
        $created = $this->idempotentPost('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'category_id' => $this->serviceCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Solar water pump & tank plumbing',
            'description' => 'Install solar submersible pump and connect overhead tank.',
            'budget_min_kobo' => 10000000,
            'budget_max_kobo' => 50000000,
        ])->assertCreated();

        $requestId = $created->json('data.id');

        // 2. Provider sends Quote v1 for ₦400,000.
        Sanctum::actingAs($this->provider);
        $quoted = $this->idempotentPost("/api/v1/requests/{$requestId}/quotes", [
            'version' => $created->json('data.version'),
            'amount_kobo' => 40000000,
            'scope' => 'Complete pump installation, non-return valve and tank float switch.',
            'estimated_days' => 2,
        ])->assertOk();

        $quoteId = $quoted->json('data.latest_quote.id');

        // 3. Customer accepts the ₦400,000 quote → linked protected service Order is created.
        Sanctum::actingAs($this->customer);
        $accepted = $this->idempotentPost("/api/v1/requests/{$requestId}/quotes/{$quoteId}/accept", [
            'version' => $quoted->json('data.version'),
        ])->assertOk()
            ->assertJsonPath('data.agreed_amount_kobo', 40000000)
            ->assertJsonPath('data.order.total_kobo', 40000000)
            ->assertJsonPath('data.order.fulfilment_state', 'awaiting_payment')
            ->assertJsonPath('data.order.funds_state', 'awaiting_collection');

        $orderId = $accepted->json('data.order_id');
        $this->assertNotNull($orderId);

        // 4. Customer initiates protected payment via POST /api/v1/requests/{id}/pay.
        $payRes = $this->idempotentPost("/api/v1/requests/{$requestId}/pay", [])
            ->assertOk()
            ->assertJsonPath('data.order_id', $orderId);

        $this->assertStringStartsWith('https://checkout.paystack.com/', (string) $payRes->json('data.checkout_url'));

        // 5. Customer returns from Paystack → check payment verifies ₦400,000 and holds funds in ledger.
        $this->postJson("/api/v1/orders/{$orderId}/payment/check")
            ->assertOk()
            ->assertJsonPath('data.kind', 'service')
            ->assertJsonPath('data.service_request_id', $requestId)
            ->assertJsonPath('data.total_kobo', 40000000)
            ->assertJsonPath('data.fulfilment_state', 'accepted')
            ->assertJsonPath('data.funds_state', 'held');

        $balances = app(Balances::class);
        $this->assertSame(40000000, $balances->held($orderId));

        // Customer cannot cancel the service request after paying into escrow.
        $freshRequest = $this->getJson("/api/v1/requests/{$requestId}")
            ->assertOk()
            ->assertJsonPath('data.order.funds_state', 'held');

        $this->idempotentPost("/api/v1/requests/{$requestId}/cancel", [
            'version' => $freshRequest->json('data.version'),
        ])->assertStatus(409)
            ->assertJsonPath('code', 'invalid_transition');

        // 6. Provider starts and completes the job on the service request → Order syncs automatically.
        Sanctum::actingAs($this->provider);
        $started = $this->idempotentPost("/api/v1/requests/{$requestId}/start", [
            'version' => $freshRequest->json('data.version'),
        ])->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.order.fulfilment_state', 'dispatched');

        $completed = $this->idempotentPost("/api/v1/requests/{$requestId}/complete", [
            'version' => $started->json('data.version'),
            'note' => 'Pump installed and tested at full flow.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completion_submitted')
            ->assertJsonPath('data.order.fulfilment_state', 'completion_submitted');

        // 7. Customer confirms completion on the service request → Order becomes completed & release_eligible!
        Sanctum::actingAs($this->customer);
        $this->idempotentPost("/api/v1/requests/{$requestId}/confirm", [
            'version' => $completed->json('data.version'),
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.order.fulfilment_state', 'completed')
            ->assertJsonPath('data.order.funds_state', 'release_eligible');

        $order = Order::findOrFail($orderId);
        $this->assertSame('completed', $order->fulfilment_state->value);
        $this->assertSame('release_eligible', $order->funds_state->value);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function idempotentPost(string $uri, array $body): TestResponse
    {
        return $this->postJson($uri, $body, ['Idempotency-Key' => (string) Str::uuid()]);
    }
}
