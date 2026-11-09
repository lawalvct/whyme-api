<?php

namespace Tests\Feature\Orders;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * After payment: the seller accepts, sends and marks delivered; the buyer confirms
 * (ORD06, ORD07, STA01, DSP01). Every step is the right person's, in order, on the
 * current version, and repeating one changes nothing.
 */
class OrderFulfilmentTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $buyer;

    private Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, DraftTermsSeeder::class]);
        Event::fake([OrderUpdated::class]);

        $this->seller = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Okafor']);
        $this->buyer = User::factory()->create(['first_name' => 'Bisi', 'last_name' => 'Bello']);
        $this->listing = new Listing([
            'seller_id' => $this->seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => 'Tecno Spark 20', 'description' => 'Brand new, sealed box.', 'price_kobo' => 1_450_000, 'fulfilment' => ['pickup'],
        ]);
        $this->listing->status = 'published';
        $this->listing->published_at = now();
        $this->listing->save();
    }

    public function test_the_seller_accepts_sends_and_delivers_then_the_buyer_confirms(): void
    {
        $order = $this->paidOrder();

        Sanctum::actingAs($this->seller);
        $this->act($order, 'accept', 1)->assertOk()->assertJsonPath('data.fulfilment_state', 'accepted')->assertJsonPath('data.version', 2);
        $this->act($order, 'dispatch', 2, ['note' => 'Ready at the shop from 10am'])->assertOk()->assertJsonPath('data.fulfilment_state', 'dispatched');
        $this->act($order, 'complete', 3)->assertOk()
            ->assertJsonPath('data.fulfilment_state', 'completion_submitted')
            ->assertJsonPath('data.funds_state', 'held');

        Sanctum::actingAs($this->buyer);
        $this->act($order, 'confirm', 4)->assertOk()
            ->assertJsonPath('data.fulfilment_state', 'completed')
            ->assertJsonPath('data.funds_state', 'release_eligible');

        // Confirming twice (a double tap, or a retry from an old screen) is harmless (STA01).
        $this->act($order, 'confirm', 1)->assertOk()->assertJsonPath('data.version', 5);

        // Both sides see the history, with what the seller wrote.
        $events = $this->getJson("/api/v1/orders/{$order->id}")->json('data.events');
        $this->assertContains(['domain' => 'fulfilment', 'to' => 'dispatched', 'actor' => 'seller', 'note' => 'Ready at the shop from 10am'], array_map(fn ($e) => array_diff_key($e, ['at' => 0]), $events));
        $this->assertSame('release_eligible', end($events)['to']);
        Event::assertDispatchedTimes(OrderUpdated::class, 4);
    }

    public function test_the_seller_can_mark_it_handed_over_without_sending_it_first(): void
    {
        $order = $this->paidOrder(['fulfilment_state' => 'accepted', 'version' => 2]);

        Sanctum::actingAs($this->seller);
        $this->act($order, 'complete', 2)->assertOk()->assertJsonPath('data.fulfilment_state', 'completion_submitted');
    }

    public function test_each_side_can_only_take_its_own_steps(): void
    {
        $order = $this->paidOrder();

        Sanctum::actingAs($this->buyer);
        $this->act($order, 'accept', 1)->assertForbidden()->assertJsonPath('code', 'forbidden');

        $order->forceFill(['fulfilment_state' => 'completion_submitted'])->save();
        Sanctum::actingAs($this->seller);
        $this->act($order, 'confirm', 1)->assertForbidden();

        Sanctum::actingAs(User::factory()->create());
        $this->act($order, 'confirm', 1)->assertNotFound();
    }

    public function test_steps_out_of_order_or_from_an_old_screen_get_the_current_order_back(): void
    {
        $order = $this->paidOrder();

        Sanctum::actingAs($this->seller);
        $this->act($order, 'dispatch', 1)->assertStatus(409)
            ->assertJsonPath('code', 'invalid_transition')
            ->assertJsonPath('data.fulfilment_state', 'paid');
        $this->act($order, 'accept', 7)->assertStatus(409)
            ->assertJsonPath('code', 'conflict')
            ->assertJsonPath('data.version', 1);

        // The buyer can't confirm before the seller has sent it or handed it over.
        $this->act($order, 'accept', 1)->assertOk();
        Sanctum::actingAs($this->buyer);
        $this->act($order, 'confirm', 2)->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
    }

    public function test_declining_a_paid_order_needs_a_reason_and_keeps_the_money_held_for_a_refund(): void
    {
        $order = $this->paidOrder();

        Sanctum::actingAs($this->seller);
        $this->act($order, 'decline', 1)->assertUnprocessable()->assertJsonValidationErrors('note', 'fields');
        $this->act($order, 'decline', 1, ['note' => 'Sorry, the last one was sold in the shop'])->assertOk()
            ->assertJsonPath('data.fulfilment_state', 'cancelled')
            ->assertJsonPath('data.funds_state', 'held');

        $fresh = $order->fresh();
        $this->assertSame('refund_due', $fresh->attention);
        $this->assertNotNull($fresh->cancelled_at);

        Sanctum::actingAs($this->buyer);
        $this->assertSame('Sorry, the last one was sold in the shop', collect($this->getJson("/api/v1/orders/{$order->id}")->json('data.events'))->firstWhere('to', 'cancelled')['note']);
        // A paid order can't be "cancelled" by the buyer: that's a refund, which WHY ME handles.
        $this->act($order, 'cancel', 2)->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
    }

    public function test_the_buyer_can_cancel_an_unpaid_order(): void
    {
        $order = $this->paidOrder(['fulfilment_state' => 'awaiting_payment', 'funds_state' => 'awaiting_collection', 'paid_at' => null]);

        Sanctum::actingAs($this->buyer);
        $this->act($order, 'cancel', 1)->assertOk()
            ->assertJsonPath('data.fulfilment_state', 'cancelled')
            ->assertJsonPath('data.funds_state', 'awaiting_collection');
        $this->postJson("/api/v1/orders/{$order->id}/pay")->assertStatus(409)->assertJsonPath('code', 'order_cancelled');
    }

    public function test_confirming_keeps_the_money_held_when_staff_must_look_at_the_order(): void
    {
        $order = $this->paidOrder(['fulfilment_state' => 'completion_submitted', 'attention' => 'stock_short']);

        Sanctum::actingAs($this->buyer);
        $this->act($order, 'confirm', 1)->assertOk()
            ->assertJsonPath('data.fulfilment_state', 'completed')
            ->assertJsonPath('data.funds_state', 'held');
    }

    public function test_notes_cannot_carry_contact_details(): void
    {
        $order = $this->paidOrder(['fulfilment_state' => 'accepted']);

        Sanctum::actingAs($this->seller);
        $this->act($order, 'dispatch', 1, ['note' => 'Call me on 08031234567 when you arrive'])->assertUnprocessable()->assertJsonPath('code', 'content_blocked');
        $this->assertSame('accepted', $order->fresh()->fulfilment_state->value);
    }

    public function test_counts_show_what_waits_for_each_side(): void
    {
        $this->paidOrder();
        $this->paidOrder(['fulfilment_state' => 'dispatched']);

        Sanctum::actingAs($this->seller);
        $this->getJson('/api/v1/me/orders/counts')->assertOk()->assertJsonPath('data.selling', 1)->assertJsonPath('data.buying', 0);

        Sanctum::actingAs($this->buyer);
        $this->getJson('/api/v1/me/orders/counts')->assertJsonPath('data.selling', 0)->assertJsonPath('data.buying', 1);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function act(Order $order, string $action, int $version, array $body = []): TestResponse
    {
        return $this->postJson("/api/v1/orders/{$order->id}/$action", $body + ['version' => $version]);
    }

    /**
     * A paid product order (as MarkOrderPaid leaves it), with overrides.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function paidOrder(array $overrides = []): Order
    {
        $order = new Order;
        $order->forceFill($overrides + [
            'number' => 'WM-'.strtoupper(substr(md5(uniqid()), 0, 8)),
            'buyer_id' => $this->buyer->id,
            'seller_id' => $this->seller->id,
            'listing_id' => $this->listing->id,
            'kind' => 'product',
            'title' => $this->listing->title,
            'snapshot' => ['seller_name' => 'Ada Phones'],
            'quantity' => 1,
            'unit_price_kobo' => 1_450_000,
            'subtotal_kobo' => 1_450_000,
            'total_kobo' => 1_450_000,
            'fulfilment_method' => 'pickup',
            'terms_version_id' => TermsVersion::where('type', 'buyer')->value('id'),
            'fulfilment_state' => 'paid',
            'funds_state' => 'held',
            'paid_at' => now(),
        ])->save();

        return $order;
    }
}
