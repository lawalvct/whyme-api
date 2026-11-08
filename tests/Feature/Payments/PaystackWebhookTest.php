<?php

namespace Tests\Feature\Payments;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\LedgerEntry;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\ProviderEvent;
use App\Modules\Platform\Services\Features;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Paystack webhooks and reconciliation (PAY04, PAY06, PAY07, AT27, AT28): a signature is
 * required, the payment is re-verified through the API, and a replay changes nothing.
 */
class PaystackWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const TOTAL = 1_450_000;

    private PaymentIntent $intent;

    private string $verifyStatus = 'success';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, FeatureFlagSeeder::class, DraftTermsSeeder::class]);
        app(Features::class)->set('protected_checkout_enabled', true);
        Event::fake([OrderUpdated::class]);
        Http::preventStrayRequests();
        Http::fake([
            'api.paystack.co/transaction/initialize' => fn (HttpRequest $r) => Http::response(['status' => true, 'data' => [
                'authorization_url' => 'https://checkout.paystack.com/x', 'access_code' => 'x', 'reference' => $r['reference'],
            ]]),
            'api.paystack.co/transaction/verify/*' => fn (HttpRequest $r) => Http::response(['status' => true, 'data' => [
                'id' => 4099260516, 'status' => $this->verifyStatus, 'reference' => basename($r->url()),
                'amount' => self::TOTAL, 'currency' => 'NGN', 'fees' => 31_750, 'channel' => 'bank_transfer',
            ]]),
        ]);

        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = new Listing([
            'seller_id' => $seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => 'Tecno Spark 20', 'description' => 'Brand new, sealed box.', 'price_kobo' => self::TOTAL, 'fulfilment' => ['pickup'],
        ]);
        $listing->status = 'published';
        $listing->published_at = now();
        $listing->save();

        Sanctum::actingAs($buyer);
        $order = $this->postJson('/api/v1/orders', ['listing_id' => $listing->id, 'quantity' => 1, 'fulfilment_method' => 'pickup', 'accept_terms' => true])->json('data.id');
        $this->intent = PaymentIntent::findOrFail($this->postJson("/api/v1/orders/$order/pay")->json('data.reference'));
    }

    public function test_a_webhook_without_a_valid_signature_is_refused(): void
    {
        $body = $this->chargeSuccess();

        $this->webhook($body, ['x-paystack-signature' => 'not-a-signature'])->assertUnauthorized();
        $this->webhook($body, [])->assertUnauthorized();
        // Signed with the right secret, but too old to trust (a captured webhook replayed later).
        $old = time() - 600;
        $this->webhook($body, ['Paystack-Signature' => "t=$old,v1=".hash_hmac('sha512', "$old.$body", 'whsec_phpunit')])->assertUnauthorized();

        $this->assertSame(0, ProviderEvent::count());
        $this->assertSame('awaiting_payment', $this->order()->fulfilment_state->value);
    }

    public function test_a_signed_charge_success_is_verified_with_paystack_then_applied_once(): void
    {
        $body = $this->chargeSuccess();
        $legacy = ['x-paystack-signature' => hash_hmac('sha512', $body, 'sk_test_phpunit')];

        $this->webhook($body, $legacy)->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transaction/verify/'.$this->intent->id));
        $this->assertSame('paid', $this->order()->fulfilment_state->value);
        $this->assertSame('held', $this->order()->funds_state->value);
        $this->assertSame('bank_transfer', $this->intent->fresh()->channel);

        // Paystack resends until it gets a 200; a replay is stored once and does nothing.
        $this->webhook($body, $legacy)->assertOk();
        $this->assertSame(1, ProviderEvent::count());
        $this->assertSame(3, LedgerEntry::count());
        $this->assertSame(0, (int) LedgerEntry::sum('amount_kobo'));
    }

    public function test_the_newer_signature_header_is_accepted(): void
    {
        $body = $this->chargeSuccess();
        $t = time();
        $signature = hash_hmac('sha512', "$t.$body", 'whsec_phpunit');

        $this->webhook($body, ['Paystack-Signature' => "t=$t,v1=whk_test:$signature"])->assertOk();
        $this->assertSame('paid', $this->order()->fulfilment_state->value);
    }

    public function test_the_webhook_body_alone_never_marks_an_order_paid(): void
    {
        // The webhook claims success, but Paystack's own API says it isn't paid.
        $this->verifyStatus = 'abandoned';
        $body = $this->chargeSuccess();

        $this->webhook($body, ['x-paystack-signature' => hash_hmac('sha512', $body, 'sk_test_phpunit')])->assertOk();
        $this->assertSame('awaiting_payment', $this->order()->fulfilment_state->value);
        $this->assertSame(0, LedgerEntry::count());
    }

    public function test_reconciliation_picks_up_a_payment_whose_webhook_never_came(): void
    {
        $this->makeDue();
        $this->verifyStatus = 'pending';
        $this->artisan('whyme:payments-reconcile')->assertSuccessful();
        $this->assertSame('pending_verification', $this->intent->fresh()->state->value);

        $this->makeDue();
        $this->verifyStatus = 'success';
        $this->artisan('whyme:payments-reconcile')->expectsOutputToContain('succeeded 1')->assertSuccessful();

        $this->assertSame('paid', $this->order()->fulfilment_state->value);
        $this->assertNull($this->intent->fresh()->next_check_at);
    }

    private function makeDue(): void
    {
        PaymentIntent::whereKey($this->intent->id)->update(['next_check_at' => now()->subMinute()]);
    }

    private function chargeSuccess(): string
    {
        return (string) json_encode(['event' => 'charge.success', 'data' => [
            'id' => 4099260516, 'status' => 'success', 'reference' => $this->intent->id, 'amount' => self::TOTAL, 'currency' => 'NGN',
        ]]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function webhook(string $body, array $headers): TestResponse
    {
        return $this->call('POST', '/api/webhooks/paystack', [], [], [], $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json']), $body);
    }

    private function order(): Order
    {
        return Order::findOrFail($this->intent->payable_id);
    }
}
