<?php

namespace Tests\Feature\Orders;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\RefundPolicy;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\LedgerEntry;
use App\Modules\Ledger\Services\Balances;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Actions\CheckCollection;
use App\Modules\Payments\Models\PaymentIntent;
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
 * Buy with protection, end to end against a faked Paystack (JRN01, PAY04, PAY06, docs/01 §8.4).
 */
class ProtectedCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE = 1_450_000; // ₦14,500

    private User $seller;

    private User $buyer;

    private Listing $listing;

    /** What the faked Paystack verify endpoint answers. */
    private array $verify = ['status' => 'abandoned'];

    private bool $paystackDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, FeatureFlagSeeder::class, DraftTermsSeeder::class]);
        app(Features::class)->set('protected_checkout_enabled', true);

        $this->seller = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Okafor']);
        $this->buyer = User::factory()->create(['first_name' => 'Bisi', 'last_name' => 'Bello']);
        $this->listing = $this->product(['quantity' => 5, 'fulfilment' => ['pickup', 'delivery']]);

        Event::fake([OrderUpdated::class]);
        Http::preventStrayRequests();
        Http::fake([
            'api.paystack.co/transaction/initialize' => fn (HttpRequest $r) => $this->paystackDown
                ? Http::response(['status' => false, 'message' => 'Service unavailable'], 503)
                : Http::response(['status' => true, 'message' => 'Authorization URL created', 'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/'.strtolower($r['reference']),
                    'access_code' => 'ac_'.strtolower($r['reference']),
                    'reference' => $r['reference'],
                ]]),
            'api.paystack.co/transaction/verify/*' => fn (HttpRequest $r) => Http::response(['status' => true, 'message' => 'Verification successful', 'data' => $this->verify + [
                'id' => 4099260516,
                'reference' => basename($r->url()),
                'currency' => 'NGN',
                'channel' => 'card',
                'gateway_response' => 'Successful',
            ]]),
        ]);
        Sanctum::actingAs($this->buyer);
    }

    public function test_the_quote_is_worked_out_by_the_server(): void
    {
        $this->postJson('/api/v1/checkout/quote', ['listing_id' => $this->listing->id, 'quantity' => 2, 'fulfilment_method' => 'delivery'])
            ->assertOk()
            ->assertJsonPath('data.unit_price_kobo', self::PRICE)
            ->assertJsonPath('data.subtotal_kobo', 2 * self::PRICE)
            ->assertJsonPath('data.total_kobo', 2 * self::PRICE)
            ->assertJsonPath('data.fulfilment_options', ['pickup', 'delivery'])
            ->assertJsonPath('data.terms.version', '0.1-draft');
    }

    public function test_checkout_stays_closed_until_the_owner_switches_it_on(): void
    {
        app(Features::class)->set('protected_checkout_enabled', false);

        $this->postJson('/api/v1/checkout/quote', ['listing_id' => $this->listing->id, 'quantity' => 1, 'fulfilment_method' => 'pickup'])
            ->assertForbidden()
            ->assertJsonPath('code', 'checkout_unavailable');
    }

    public function test_what_cannot_be_bought(): void
    {
        $quote = fn (array $body) => $this->postJson('/api/v1/checkout/quote', $body + ['quantity' => 1, 'fulfilment_method' => 'pickup']);

        $quote(['listing_id' => $this->listing->id, 'quantity' => 6])->assertStatus(409)->assertJsonPath('code', 'not_enough_stock')->assertJsonPath('available_quantity', 5);
        $quote(['listing_id' => $this->product(['fulfilment' => ['pickup']])->id, 'fulfilment_method' => 'delivery'])->assertJsonPath('code', 'fulfilment_not_offered');
        $quote(['listing_id' => $this->product(['kind' => 'service'])->id])->assertJsonPath('code', 'not_buyable');
        $quote(['listing_id' => $this->product([], published: false)->id])->assertStatus(409)->assertJsonPath('code', 'listing_unavailable');

        Sanctum::actingAs($this->seller);
        $quote(['listing_id' => $this->listing->id])->assertJsonPath('code', 'cannot_buy_own');
    }

    public function test_buying_needs_a_confirmed_phone_and_the_terms_acknowledged(): void
    {
        $this->placeOrder(['accept_terms' => false])->assertUnprocessable()->assertJsonValidationErrors('accept_terms', 'fields');

        Sanctum::actingAs(User::factory()->unverifiedPhone()->create());
        $this->placeOrder()->assertForbidden()->assertJsonPath('code', 'phone_unverified');
    }

    public function test_delivery_details_cannot_carry_a_phone_number(): void
    {
        $this->placeOrder(['fulfilment_method' => 'delivery', 'delivery' => ['location_id' => $this->area(), 'address' => '12 Okumagba Avenue, Warri', 'note' => 'Call me on 08031234567']])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'content_blocked');
    }

    public function test_placing_an_order_saves_what_was_agreed_and_a_retry_returns_the_same_order(): void
    {
        $first = $this->placeOrder(['quantity' => 2], key: 'order-tap-0001-abcdef')->assertCreated()
            ->assertJsonPath('data.role', 'buyer')
            ->assertJsonPath('data.fulfilment_state', 'awaiting_payment')
            ->assertJsonPath('data.funds_state', 'awaiting_collection')
            ->assertJsonPath('data.total_kobo', 2 * self::PRICE)
            ->assertJsonPath('data.other_party.name', 'Ada O.');
        $this->assertMatchesRegularExpression('/^WM-[2-9A-Z]{8}$/', $first->json('data.number'));

        $this->placeOrder(['quantity' => 2], key: 'order-tap-0001-abcdef')->assertCreated()->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, Order::count());

        // A later price change doesn't touch the order (ORD01).
        $this->listing->forceFill(['price_kobo' => 2_000_000])->save();
        $this->getJson('/api/v1/orders/'.$first->json('data.id'))->assertJsonPath('data.unit_price_kobo', self::PRICE);
    }

    public function test_the_order_keeps_the_returns_policy_buyers_were_shown(): void
    {
        $policy = new RefundPolicy;
        $policy->forceFill(['listing_id' => $this->listing->id, 'accepts_returns' => true, 'return_days' => 7, 'conditions' => 'Unused, sealed box.', 'state' => RefundPolicy::PENDING])->save();

        // Not approved yet: buyers weren't shown it, so the order doesn't carry it.
        $this->placeOrder(['quantity' => 1])->assertCreated()->assertJsonPath('data.refund_policy', null);

        $policy->forceFill(['state' => RefundPolicy::APPROVED])->save();
        $id = $this->placeOrder(['quantity' => 2])->assertCreated()
            ->assertJsonPath('data.refund_policy.accepts_returns', true)
            ->assertJsonPath('data.refund_policy.return_days', 7)
            ->json('data.id');

        // A later change to the policy doesn't touch the order.
        $policy->forceFill(['accepts_returns' => false, 'return_days' => null, 'state' => RefundPolicy::PENDING])->save();
        $this->getJson("/api/v1/orders/{$id}")->assertJsonPath('data.refund_policy.return_days', 7);
    }

    public function test_pay_opens_paystack_for_the_order_total_and_tapping_again_reuses_the_same_checkout(): void
    {
        $order = $this->placeOrder(['quantity' => 2])->json('data');

        $pay = $this->postJson("/api/v1/orders/{$order['id']}/pay")->assertOk()->assertJsonPath('data.order.payment.state', 'awaiting_payment');
        $reference = $pay->json('data.reference');
        $this->assertSame('https://checkout.paystack.com/'.strtolower($reference), $pay->json('data.checkout_url'));

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transaction/initialize')
            && $r->hasHeader('Authorization', 'Bearer sk_test_phpunit')
            && $r['amount'] === (string) (2 * self::PRICE)
            && $r['reference'] === $reference
            && $r['callback_url'] === "http://web.test/orders/{$order['id']}"
            && $r['email'] === strtolower($this->buyer->id).'@example.com');

        // Not paid yet (Paystack says "abandoned"): the same page comes back, no second transaction.
        $this->postJson("/api/v1/orders/{$order['id']}/pay")->assertOk()->assertJsonPath('data.reference', $reference);
        Http::assertSentCount(2); // one initialize, then one verify before reusing it
        $this->assertSame(1, PaymentIntent::count());
    }

    public function test_coming_back_from_paystack_marks_the_order_paid_only_after_the_server_checks(): void
    {
        $order = $this->placeOrder(['quantity' => 2, 'fulfilment_method' => 'delivery', 'delivery' => ['location_id' => $this->area(), 'address' => '12 Okumagba Avenue, Warri', 'note' => 'Blue gate']])->json('data');
        $this->postJson("/api/v1/orders/{$order['id']}/pay")->assertOk();

        // Still unpaid at Paystack: coming back changes nothing.
        $this->postJson("/api/v1/orders/{$order['id']}/payment/check")->assertOk()->assertJsonPath('data.fulfilment_state', 'awaiting_payment');

        $this->verify = ['status' => 'success', 'amount' => 2 * self::PRICE, 'fees' => 53_500, 'paid_at' => '2026-11-08T10:00:00.000Z'];
        $this->postJson("/api/v1/orders/{$order['id']}/payment/check")->assertOk()
            ->assertJsonPath('data.fulfilment_state', 'paid')
            ->assertJsonPath('data.funds_state', 'held')
            ->assertJsonPath('data.payment.state', 'succeeded')
            ->assertJsonPath('data.payment.channel', 'card');

        // Ledger: gateway balance + fee = money held for the buyer, and everything balances (§8.5).
        $balances = app(Balances::class);
        $this->assertSame(2 * self::PRICE, $balances->held($order['id']));
        $this->assertSame(2 * self::PRICE - 53_500, $balances->balance(Accounts::gatewayBalance('paystack')));
        $this->assertSame(53_500, $balances->balance(Accounts::PROCESSING_FEES));
        $this->assertSame(0, (int) LedgerEntry::sum('amount_kobo'));
        $this->assertSame(3, $this->listing->fresh()->quantity);
        Event::assertDispatched(OrderUpdated::class);

        // Checking again (or a late webhook) posts nothing twice.
        $this->postJson("/api/v1/orders/{$order['id']}/payment/check")->assertOk();
        $this->assertSame(3, LedgerEntry::count());

        // The seller now sees it, with the address and what they'll be owed, but not how the buyer paid.
        Sanctum::actingAs($this->seller);
        $this->getJson('/api/v1/me/orders?role=selling')->assertOk()
            ->assertJsonPath('data.0.id', $order['id'])
            ->assertJsonPath('data.0.role', 'seller')
            ->assertJsonPath('data.0.other_party.name', 'Bisi B.')
            ->assertJsonPath('data.0.seller_net_kobo', 2 * self::PRICE)
            ->assertJsonPath('data.0.delivery.address', '12 Okumagba Avenue, Warri')
            ->assertJsonPath('data.0.payment', null);
        $this->postJson("/api/v1/orders/{$order['id']}/pay")->assertNotFound();
    }

    public function test_a_payment_that_does_not_match_the_order_goes_to_finance_not_to_paid(): void
    {
        $order = $this->placeOrder()->json('data');
        $this->postJson("/api/v1/orders/{$order['id']}/pay")->assertOk();

        $this->verify = ['status' => 'success', 'amount' => 100, 'fees' => 2];
        $this->postJson("/api/v1/orders/{$order['id']}/payment/check")->assertOk()
            ->assertJsonPath('data.fulfilment_state', 'awaiting_payment')
            ->assertJsonPath('data.payment.state', 'reconciliation_required');
        $this->assertSame(0, LedgerEntry::count());
        // Finance sees it in the "Needs staff" queue, not only on the payment row.
        $this->assertSame('payment_mismatch', Order::findOrFail($order['id'])->attention);
    }

    public function test_a_payment_still_pending_when_the_checks_stop_goes_to_staff_and_can_still_be_applied(): void
    {
        $order = $this->placeOrder()->json('data');
        $this->postJson("/api/v1/orders/{$order['id']}/pay")->assertOk();
        $intent = PaymentIntent::where('payable_id', $order['id'])->firstOrFail();

        // A bank transfer Paystack still calls "ongoing" two days later.
        $this->verify = ['status' => 'ongoing'];
        $this->travel(49)->hours();
        $intent->forceFill(['next_check_at' => now()->subMinute()])->save();
        $this->artisan('whyme:payments-reconcile')->assertSuccessful();

        $intent->refresh();
        $this->assertSame('pending_verification', $intent->state->value, 'Still open: a late answer can apply it.');
        $this->assertNull($intent->next_check_at);
        $fresh = Order::findOrFail($order['id']);
        $this->assertSame('payment_unresolved', $fresh->attention);
        $this->assertSame('awaiting_payment', $fresh->fulfilment_state->value);

        // The money arrives after all: a webhook or a staff check applies it and clears the flag.
        $this->verify = ['status' => 'success', 'amount' => self::PRICE, 'fees' => 21_750];
        app(CheckCollection::class)->handle($intent, 'staff');
        $paid = Order::findOrFail($order['id']);
        $this->assertSame('paid', $paid->fulfilment_state->value);
        $this->assertNull($paid->attention);
    }

    public function test_a_flagged_payment_that_finally_fails_clears_the_flag(): void
    {
        $order = $this->placeOrder()->json('data');
        $this->postJson("/api/v1/orders/{$order['id']}/pay")->assertOk();
        $intent = PaymentIntent::where('payable_id', $order['id'])->firstOrFail();
        $this->verify = ['status' => 'ongoing'];
        $this->travel(49)->hours();
        app(CheckCollection::class)->handle($intent, 'reconcile');
        $this->assertSame('payment_unresolved', Order::findOrFail($order['id'])->attention);

        $this->verify = ['status' => 'failed'];
        app(CheckCollection::class)->handle($intent->fresh(), 'staff');
        $this->assertSame('failed', $intent->fresh()->state->value);
        $this->assertNull(Order::findOrFail($order['id'])->attention);

        // An abandoned checkout is not a problem for staff, however old.
        $other = $this->placeOrder(['quantity' => 2])->json('data');
        $this->postJson("/api/v1/orders/{$other['id']}/pay")->assertOk();
        $this->verify = ['status' => 'abandoned'];
        $this->travel(49)->hours();
        app(CheckCollection::class)->handle(PaymentIntent::where('payable_id', $other['id'])->firstOrFail(), 'reconcile');
        $this->assertNull(Order::findOrFail($other['id'])->attention);
    }

    public function test_the_seller_and_strangers_cannot_see_an_unpaid_order(): void
    {
        $order = $this->placeOrder()->json('data');

        Sanctum::actingAs($this->seller);
        $this->getJson("/api/v1/orders/{$order['id']}")->assertNotFound();
        $this->getJson('/api/v1/me/orders?role=selling')->assertJsonCount(0, 'data');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/orders/{$order['id']}")->assertNotFound();
    }

    public function test_an_order_for_a_listing_taken_down_since_cannot_be_paid(): void
    {
        $order = $this->placeOrder()->json('data');
        $this->listing->forceFill(['status' => 'paused'])->save();

        $this->postJson("/api/v1/orders/{$order['id']}/pay")->assertStatus(409)->assertJsonPath('code', 'listing_unavailable');
        Http::assertNothingSent();
    }

    public function test_paystack_being_down_takes_no_money_and_can_be_retried(): void
    {
        $order = $this->placeOrder()->json('data');
        $this->paystackDown = true;

        $this->postJson("/api/v1/orders/{$order['id']}/pay")->assertStatus(503)
            ->assertJsonPath('code', 'payment_gateway_unavailable')
            ->assertJsonPath('retryable', true);
        $this->getJson("/api/v1/orders/{$order['id']}")->assertJsonPath('data.fulfilment_state', 'awaiting_payment');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function placeOrder(array $overrides = [], ?string $key = null): TestResponse
    {
        return $this->postJson('/api/v1/orders', $overrides + [
            'listing_id' => $this->listing->id,
            'quantity' => 1,
            'fulfilment_method' => 'pickup',
            'accept_terms' => true,
        ], $key ? ['Idempotency-Key' => $key] : []);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes = [], bool $published = true): Listing
    {
        $listing = new Listing($attributes + [
            'seller_id' => $this->seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'phones-'.uniqid(), 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => 'Tecno Spark 20', 'description' => 'Brand new, sealed box.', 'price_kobo' => self::PRICE, 'fulfilment' => ['pickup'],
        ]);
        $listing->status = $published ? 'published' : 'draft';
        $listing->published_at = $published ? now() : null;
        $listing->save();

        return $listing;
    }

    private function area(): int
    {
        return Location::where('slug', 'warri-south')->firstOrFail()->id;
    }
}
