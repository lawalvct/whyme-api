<?php

namespace Tests\Feature\Disputes;

use App\Filament\Resources\Disputes\Pages\ListDisputes;
use App\Filament\Resources\Disputes\Pages\ViewDispute;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * "Report a problem" (DSP02–DSP04, STA04): the buyer reports, the money is held, both
 * sides add their story, staff decide. A dispute and a confirmation can't both win.
 */
class DisputeTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $buyer;

    private Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, DraftTermsSeeder::class, StaffRolesSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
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

    public function test_reporting_a_problem_holds_the_money_and_blocks_confirmation(): void
    {
        $order = $this->order(['fulfilment_state' => 'completion_submitted']);

        Sanctum::actingAs($this->buyer);
        $id = $this->report($order)->assertCreated()
            ->assertJsonPath('data.state', 'open')
            ->assertJsonPath('data.role', 'buyer')
            ->assertJsonPath('data.amount_kobo', 1_450_000)
            ->assertJsonPath('data.can_withdraw', true)
            ->json('data.id');

        // A second tap returns the report already open.
        $this->report($order)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertSame(1, Dispute::count());

        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.dispute.id', $id)
            ->assertJsonPath('data.dispute.active', true)
            ->assertJsonPath('data.can_report_problem', false);
        $this->postJson("/api/v1/orders/{$order->id}/confirm", ['version' => $order->fresh()->version])
            ->assertStatus(409)
            ->assertJsonPath('code', 'dispute_open');
        Event::assertDispatched(OrderUpdated::class);
    }

    public function test_a_report_after_confirming_takes_the_money_back_to_held(): void
    {
        $order = $this->order(['fulfilment_state' => 'completed', 'funds_state' => 'release_eligible']);

        Sanctum::actingAs($this->buyer);
        $this->report($order)->assertCreated();
        $this->assertSame('held', $order->fresh()->funds_state->value);
    }

    public function test_only_the_buyer_of_a_paid_order_with_money_still_held_can_report(): void
    {
        Sanctum::actingAs($this->buyer);
        $unpaid = $this->order(['fulfilment_state' => 'awaiting_payment', 'funds_state' => 'awaiting_collection', 'paid_at' => null]);
        $this->report($unpaid)->assertStatus(409)->assertJsonPath('code', 'dispute_not_allowed');
        $released = $this->order(['fulfilment_state' => 'completed', 'funds_state' => 'released']);
        $this->report($released)->assertStatus(409)->assertJsonPath('code', 'dispute_not_allowed');

        $order = $this->order();
        Sanctum::actingAs($this->seller);
        $this->report($order)->assertForbidden();
        Sanctum::actingAs(User::factory()->create());
        $this->report($order)->assertNotFound();
    }

    public function test_both_sides_add_their_story_and_contact_details_are_refused(): void
    {
        $order = $this->order(['fulfilment_state' => 'dispatched']);
        Sanctum::actingAs($this->buyer);
        $id = $this->report($order)->json('data.id');

        Sanctum::actingAs($this->seller);
        $this->getJson("/api/v1/disputes/$id")->assertOk()->assertJsonPath('data.role', 'seller')->assertJsonPath('data.can_withdraw', false);
        $this->postJson("/api/v1/disputes/$id/statements", ['body' => 'It was handed over at the shop on Monday.'])->assertCreated()
            ->assertJsonPath('data.statements.0.author', 'seller')
            ->assertJsonPath('data.statements.0.mine', true);
        $this->postJson("/api/v1/disputes/$id/statements", ['body' => 'Call me on 08031234567'])->assertUnprocessable()->assertJsonPath('code', 'content_blocked');

        Sanctum::actingAs($this->buyer);
        $this->getJson("/api/v1/disputes/$id")->assertJsonPath('data.statements.0.mine', false)->assertJsonCount(1, 'data.statements');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/disputes/$id")->assertNotFound();
    }

    public function test_withdrawing_puts_the_order_back_and_is_harmless_twice(): void
    {
        $order = $this->order(['fulfilment_state' => 'completed', 'funds_state' => 'release_eligible']);
        Sanctum::actingAs($this->buyer);
        $id = $this->report($order)->json('data.id');

        Sanctum::actingAs($this->seller);
        $this->postJson("/api/v1/disputes/$id/withdraw", ['version' => 1])->assertForbidden();

        Sanctum::actingAs($this->buyer);
        $this->postJson("/api/v1/disputes/$id/withdraw", ['version' => 1])->assertOk()
            ->assertJsonPath('data.state', 'closed')
            ->assertJsonPath('data.outcome', 'withdrawn')
            ->assertJsonPath('data.can_add_statement', false);
        $this->postJson("/api/v1/disputes/$id/withdraw", ['version' => 1])->assertOk();

        $this->assertSame('release_eligible', $order->fresh()->funds_state->value);
        $this->getJson("/api/v1/orders/{$order->id}")->assertJsonPath('data.can_report_problem', true);
        $this->postJson("/api/v1/disputes/$id/statements", ['body' => 'One more thing'])->assertStatus(409)->assertJsonPath('code', 'dispute_closed');
    }

    public function test_disputes_need_the_disputes_permission(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin')->get('/admin/disputes')->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->staff('finance'), 'admin')->get('/admin/disputes')->assertOk();
    }

    public function test_staff_take_the_case_ask_for_evidence_and_decide_a_partial_refund(): void
    {
        $order = $this->order(['fulfilment_state' => 'completion_submitted']);
        $dispute = $this->openedDispute($order);
        $staff = $this->staff('finance');
        $this->actingAs($staff, 'admin');

        Livewire::test(ListDisputes::class)->assertCanSeeTableRecords([$dispute]);
        Livewire::test(ViewDispute::class, ['record' => $dispute->getKey()])
            ->callAction('assign')
            ->callAction('evidence', data: ['message' => 'Seller: please share the delivery receipt.', 'due_at' => now()->addDays(2)->toDateTimeString()])
            ->callAction('resolve', data: ['outcome' => 'refund_partial', 'refund_naira' => '4000', 'note' => 'One accessory was missing; ₦4,000 goes back to the buyer.']);

        $fresh = $dispute->fresh();
        $this->assertSame('resolved', $fresh->state->value);
        $this->assertSame(400_000, $fresh->refund_kobo);
        $this->assertSame($staff->getKey(), $fresh->assigned_to);
        $this->assertNull($fresh->active_order_id);
        $this->assertSame('refund_reserved', $order->fresh()->funds_state->value);
        $this->assertSame('refund_due', $order->fresh()->attention);
        foreach (['dispute.assigned', 'dispute.evidence_requested', 'dispute.statement', 'dispute.resolved'] as $action) {
            $this->assertTrue(AuditLog::where('action', $action)->exists(), $action);
        }

        // Both sides see the request (signed WHY ME) and the outcome with its reason.
        Sanctum::actingAs($this->buyer);
        $this->getJson("/api/v1/disputes/{$dispute->id}")
            ->assertJsonPath('data.statements.0.author', 'admin')
            ->assertJsonPath('data.outcome', 'refund_partial')
            ->assertJsonPath('data.refund_kobo', 400_000)
            ->assertJsonPath('data.resolution_note', 'One accessory was missing; ₦4,000 goes back to the buyer.');
    }

    public function test_each_outcome_moves_the_order_to_the_right_states(): void
    {
        $cases = [
            'release' => ['completion_submitted', 'completed', 'release_eligible'],
            'refund_full' => ['dispatched', 'cancelled', 'refund_reserved'],
            'rework' => ['completion_submitted', 'accepted', 'held'],
        ];
        $this->actingAs($this->staff('finance'), 'admin');

        foreach ($cases as $outcome => [$from, $fulfilment, $funds]) {
            $order = $this->order(['fulfilment_state' => $from]);
            $dispute = $this->openedDispute($order);

            Livewire::test(ViewDispute::class, ['record' => $dispute->getKey()])
                ->callAction('resolve', data: ['outcome' => $outcome, 'note' => "Decided: $outcome after review."]);

            $this->assertSame($fulfilment, $order->fresh()->fulfilment_state->value, $outcome);
            $this->assertSame($funds, $order->fresh()->funds_state->value, $outcome);
        }
    }

    private function openedDispute(Order $order): Dispute
    {
        Sanctum::actingAs($this->buyer);

        return Dispute::findOrFail($this->report($order)->json('data.id'));
    }

    private function report(Order $order): TestResponse
    {
        return $this->postJson("/api/v1/orders/{$order->id}/disputes", [
            'category' => 'wrong_or_incomplete',
            'description' => 'The box came without the charger the listing promised.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = []): Order
    {
        $order = new Order;
        $order->forceFill($overrides + [
            'number' => 'WM-'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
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

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff '.$role, 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
