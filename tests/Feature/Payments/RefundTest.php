<?php

namespace Tests\Feature\Payments;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Actions\PostTransaction;
use App\Modules\Ledger\Models\LedgerEntry;
use App\Modules\Ledger\Services\Balances;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Actions\StartRefund;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Refunds through Paystack on the payment that collected the money (PAY08, DSP05): never
 * more than is held, never while a dispute is open, and "done" only when Paystack says so.
 */
class RefundTest extends TestCase
{
    use RefreshDatabase;

    private const TOTAL = 1_450_000;

    private User $seller;

    private User $buyer;

    private Listing $listing;

    private Admin $finance;

    /** What the faked Paystack says about refunds. */
    private string $createStatus = 'pending';

    private string $fetchStatus = 'processed';

    private int $createHttp = 200;

    private bool $createTimesOut = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, DraftTermsSeeder::class, StaffRolesSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Event::fake([OrderUpdated::class]);

        $this->seller = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Okafor']);
        $this->buyer = User::factory()->create(['first_name' => 'Bisi', 'last_name' => 'Bello']);
        $this->finance = Admin::create(['name' => 'Finance', 'email' => 'finance@example.com', 'password' => 'password']);
        $this->finance->assignRole('finance');
        $this->listing = new Listing([
            'seller_id' => $this->seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => 'Tecno Spark 20', 'description' => 'Brand new, sealed box.', 'price_kobo' => self::TOTAL, 'fulfilment' => ['pickup'],
        ]);
        $this->listing->status = 'published';
        $this->listing->published_at = now();
        $this->listing->save();

        Http::preventStrayRequests();
        Http::fake([
            'api.paystack.co/refund?*' => fn (HttpRequest $r) => Http::response(['status' => true, 'message' => 'Refunds retrieved', 'data' => [
                ['id' => 3018284, 'reference' => $r['reference'], 'status' => $this->fetchStatus, 'amount' => 0, 'currency' => 'NGN'],
            ]]),
            'api.paystack.co/refund' => function (HttpRequest $r) {
                if ($this->createTimesOut) {
                    throw new ConnectionException('Operation timed out');
                }

                return $this->createHttp === 200
                    ? Http::response(['status' => true, 'message' => 'Refund has been queued for processing', 'data' => [
                        'id' => 3018284, 'reference' => $r['reference'], 'status' => $this->createStatus, 'amount' => $r['amount'], 'currency' => 'NGN',
                        'expected_at' => '2026-11-20T09:21:17.016Z',
                    ]])
                    : Http::response(['status' => false, 'message' => $this->createHttp === 409 ? 'A refund with reference already exists' : 'Refund amount cannot be more than the transaction amount'], $this->createHttp);
            },
        ]);
    }

    public function test_a_declined_order_is_refunded_in_full_once_paystack_confirms(): void
    {
        [$order, $intent] = $this->paidOrder(['fulfilment_state' => 'cancelled', 'attention' => 'refund_due']);

        $refund = $this->refund($intent, self::TOTAL);
        // Paystack keeps its checkout fee and the buyer bears it (DEC09): it goes out as amount less fee.
        $this->assertSame(21_750, $refund->fee_kobo);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/refund')
            && $r['transaction'] === $intent->id && $r['amount'] === self::TOTAL - 21_750 && $r['reference'] === $refund->id);
        $this->assertSame('processing', $refund->state->value);
        $this->assertSame('refund_reserved', $order->fresh()->funds_state->value);
        $this->assertSame(0, LedgerEntry::where('ledger_transaction_id', '!=', null)->where('account', 'customer_funds_held')->where('amount_kobo', '>', 0)->count(), 'Nothing posted before Paystack confirms.');
        $this->assertTrue(AuditLog::where('action', 'refund.requested')->where('actor_id', $this->finance->id)->exists());

        $this->forceDue($refund);
        $this->artisan('whyme:payments-reconcile')->expectsOutputToContain('succeeded 1')->assertSuccessful();

        $order->refresh();
        $this->assertSame('refunded', $order->funds_state->value);
        $this->assertNull($order->attention);
        $this->assertSame(0, app(Balances::class)->held($order->id));
        $this->assertSame(0, (int) LedgerEntry::sum('amount_kobo'));
        // The fee came back out of the buyer's money: WHY ME's fee expense is recovered in full.
        $this->assertSame(0, (int) LedgerEntry::where('account', 'processing_fees')->sum('amount_kobo'));
        $this->assertSame(0, (int) LedgerEntry::where('account', 'gateway_balance:paystack')->sum('amount_kobo'));

        Sanctum::actingAs($this->buyer);
        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.funds_state', 'refunded')
            ->assertJsonPath('data.refunds.0.state', 'succeeded')
            ->assertJsonPath('data.refunds.0.amount_kobo', self::TOTAL)
            ->assertJsonPath('data.refunds.0.fee_kobo', 21_750)
            ->assertJsonPath('data.refunds.0.to_buyer_kobo', self::TOTAL - 21_750)
            ->assertJsonPath('data.refunds.0.note', 'Refund for WHY ME order');
    }

    public function test_a_partial_refund_on_a_delivered_order_leaves_the_rest_for_the_seller(): void
    {
        [$order, $intent] = $this->paidOrder(['fulfilment_state' => 'completed', 'funds_state' => 'refund_reserved', 'attention' => 'refund_due']);
        $this->createStatus = 'processed';

        $refund = $this->refund($intent, 400_000);
        $this->assertSame('succeeded', $refund->state->value);
        // The fee share is proportional: 400,000 of 1,450,000 carries 6,000 of the 21,750 fee.
        $this->assertSame(6_000, $refund->fee_kobo);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/refund') && $r['amount'] === 394_000);

        $order->refresh();
        $this->assertSame('release_eligible', $order->funds_state->value);
        $this->assertNull($order->attention);
        $this->assertSame(self::TOTAL - 400_000, app(Balances::class)->held($order->id));

        Sanctum::actingAs($this->seller);
        $this->getJson("/api/v1/orders/{$order->id}")->assertJsonPath('data.seller_net_kobo', self::TOTAL - 400_000);
    }

    public function test_refunds_are_limited_to_what_is_held_and_wait_for_an_open_dispute(): void
    {
        [$order, $intent] = $this->paidOrder(['fulfilment_state' => 'cancelled', 'attention' => 'refund_due']);

        $this->assertRefused(fn () => $this->refund($intent, self::TOTAL + 1), 'refund_amount_invalid');

        $this->createStatus = 'processed';
        $this->assertSame(15_000, $this->refund($intent, 1_000_000)->fee_kobo);
        $this->assertRefused(fn () => $this->refund($intent, 500_000), 'refund_amount_invalid'); // only 450,000 left
        // Never more than the fee Paystack took, across every refund on the payment.
        $this->assertSame(6_750, $this->refund($intent, 450_000)->fee_kobo);
        $this->assertSame(21_750, (int) Refund::where('payment_intent_id', $intent->id)->sum('fee_kobo'));
        $this->assertSame('refunded', $order->fresh()->funds_state->value);
        $this->assertRefused(fn () => $this->refund($intent, 1), 'refund_amount_invalid');

        [$disputed, $disputedIntent] = $this->paidOrder(['fulfilment_state' => 'dispatched']);
        $dispute = new Dispute;
        $dispute->forceFill(['order_id' => $disputed->id, 'opened_by' => $this->buyer->id, 'category' => 'quality', 'description' => 'Screen is cracked on arrival.', 'amount_kobo' => self::TOTAL, 'active_order_id' => $disputed->id])->save();
        $this->assertRefused(fn () => $this->refund($disputedIntent, 100_000), 'dispute_open');
        $this->assertSame(0, Refund::where('payment_intent_id', $disputedIntent->id)->count());
    }

    public function test_a_refused_refund_fails_and_the_money_stays_held_for_staff(): void
    {
        [$order, $intent] = $this->paidOrder(['fulfilment_state' => 'cancelled', 'attention' => 'refund_due']);
        $this->createHttp = 400;

        $refund = $this->refund($intent, self::TOTAL);

        $this->assertSame('failed', $refund->state->value);
        $this->assertStringContainsString('cannot be more', (string) $refund->failure_reason);
        $this->assertSame('held', $order->fresh()->funds_state->value);
        $this->assertSame('refund_failed', $order->fresh()->attention);
        $this->assertSame(self::TOTAL, app(StartRefund::class)->refundable($intent), 'A failed refund frees the money to try again.');
    }

    public function test_a_timed_out_refund_is_looked_up_by_our_reference_not_sent_again(): void
    {
        [$order, $intent] = $this->paidOrder(['fulfilment_state' => 'cancelled', 'attention' => 'refund_due']);
        $this->createTimesOut = true;

        $refund = $this->refund($intent, self::TOTAL);
        $this->assertSame('requested', $refund->state->value);
        $this->assertNotNull($refund->next_check_at);

        $this->forceDue($refund);
        $this->artisan('whyme:payments-reconcile')->assertSuccessful();

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && str_contains($r->url(), 'reference='.$refund->id));
        // The fake doesn't record the timed-out POST; what matters is that no second refund was asked for.
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'POST');
        $this->assertSame('succeeded', $refund->fresh()->state->value);
        $this->assertSame('refunded', $order->fresh()->funds_state->value);
    }

    public function test_a_duplicate_reference_fetches_the_existing_refund(): void
    {
        [, $intent] = $this->paidOrder(['fulfilment_state' => 'cancelled', 'attention' => 'refund_due']);
        $this->createHttp = 409;

        $this->assertSame('succeeded', $this->refund($intent, self::TOTAL)->state->value);
    }

    public function test_a_refund_webhook_without_our_reference_is_matched_by_the_payment_and_re_checked(): void
    {
        [$order, $intent] = $this->paidOrder(['fulfilment_state' => 'cancelled', 'attention' => 'refund_due']);
        $refund = $this->refund($intent, self::TOTAL);

        $body = (string) json_encode(['event' => 'refund.processed', 'data' => [
            'status' => 'processed', 'transaction_reference' => $intent->id, 'refund_reference' => null, 'amount' => (string) self::TOTAL, 'currency' => 'NGN',
        ]]);
        $this->call('POST', '/api/webhooks/paystack', [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json', 'x-paystack-signature' => hash_hmac('sha512', $body, 'sk_test_phpunit'),
        ]), $body)->assertOk();

        $this->assertSame('succeeded', $refund->fresh()->state->value);
        $this->assertSame('refunded', $order->fresh()->funds_state->value);
    }

    public function test_only_staff_with_refund_approval_see_the_refund_button(): void
    {
        [$order] = $this->paidOrder(['fulfilment_state' => 'cancelled', 'attention' => 'refund_due']);
        $support = Admin::create(['name' => 'Support', 'email' => 'support@example.com', 'password' => 'password']);
        $support->assignRole('support');

        $this->actingAs($support, 'admin');
        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->assertActionHidden('refund');

        $this->actingAs($this->finance, 'admin');
        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertActionVisible('refund')
            ->callAction('refund', data: ['amount_naira' => '14500', 'reason' => 'Seller declined: out of stock.', 'customer_note' => 'Sorry, the seller ran out.']);

        $this->assertSame(1, Refund::count());
        $this->assertSame('processing', Refund::first()->state->value);
        $this->assertSame(self::TOTAL, Refund::first()->amount_kobo);
    }

    private function refund(PaymentIntent $intent, int $kobo): Refund
    {
        return app(StartRefund::class)->handle($intent->fresh(), $kobo, 'Seller declined: out of stock.', 'Refund for WHY ME order', $this->finance);
    }

    private function forceDue(Refund $refund): void
    {
        Refund::whereKey($refund->id)->update(['next_check_at' => now()->subMinute()]);
    }

    private function assertRefused(callable $attempt, string $code): void
    {
        try {
            $attempt();
            $this->fail("Expected $code");
        } catch (ApiException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    /**
     * A paid order with its verified payment and the collection posted in the ledger.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{0: Order, 1: PaymentIntent}
     */
    private function paidOrder(array $overrides = []): array
    {
        $order = new Order;
        $order->forceFill($overrides + [
            'number' => 'WM-'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
            'buyer_id' => $this->buyer->id, 'seller_id' => $this->seller->id, 'listing_id' => $this->listing->id,
            'kind' => 'product', 'title' => $this->listing->title, 'snapshot' => ['seller_name' => 'Ada Phones'],
            'quantity' => 1, 'unit_price_kobo' => self::TOTAL, 'subtotal_kobo' => self::TOTAL, 'total_kobo' => self::TOTAL,
            'fulfilment_method' => 'pickup', 'terms_version_id' => TermsVersion::where('type', 'buyer')->value('id'),
            'fulfilment_state' => 'paid', 'funds_state' => 'held', 'paid_at' => now(),
        ])->save();

        $intent = PaymentIntent::create([
            'payable_type' => 'order', 'payable_id' => $order->id, 'payer_id' => $this->buyer->id,
            'gateway' => 'paystack', 'amount_kobo' => self::TOTAL, 'currency' => 'NGN',
        ]);
        $intent->forceFill(['state' => 'succeeded', 'paid_amount_kobo' => self::TOTAL, 'fees_kobo' => 21_750, 'succeeded_at' => now()])->save();

        app(PostTransaction::class)->handle('collection', 'collection:'.$intent->id, [
            'gateway_balance:paystack' => self::TOTAL - 21_750, 'processing_fees' => 21_750, 'customer_funds_held' => -self::TOTAL,
        ], orderId: $order->id, paymentIntentId: $intent->id);

        return [$order, $intent];
    }
}
