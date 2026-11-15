<?php

namespace Tests\Feature\Orders;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Actions\FlagSilentBuyers;
use App\Modules\Orders\Actions\ReleaseWithoutConfirmation;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Platform\Services\Settings;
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
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A buyer who never answers (DEC07, STA03): the seller says it was delivered, the buyer gets a
 * deadline, and when it passes in silence staff are asked to look. Nothing is released by itself.
 */
class SilentBuyerTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $buyer;

    private Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, DraftTermsSeeder::class, StaffRolesSeeder::class, FeatureFlagSeeder::class, SettingSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Event::fake([OrderUpdated::class]);

        $this->seller = User::factory()->create();
        $this->buyer = User::factory()->create();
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

    public function test_marking_it_delivered_starts_the_buyers_clock_and_both_sides_see_the_deadline(): void
    {
        $order = $this->order(['fulfilment_state' => 'accepted']);
        $this->assertNull($order->confirm_due_at);

        Sanctum::actingAs($this->seller);
        $this->act($order, 'complete', 1)->assertOk()
            ->assertJsonPath('data.buyer_response_overdue', false)
            ->assertJsonPath('data.confirm_due_at', fn ($v) => is_string($v) && abs(strtotime($v) - now()->addDays(3)->timestamp) < 5);

        // The window is the super-admin's setting.
        app(Settings::class)->set('orders.confirm_window_days', 7);
        $other = $this->order(['fulfilment_state' => 'accepted']);
        $this->act($other, 'complete', 1)->assertOk()
            ->assertJsonPath('data.confirm_due_at', fn ($v) => abs(strtotime($v) - now()->addDays(7)->timestamp) < 5);

        Sanctum::actingAs($this->buyer);
        $this->getJson("/api/v1/orders/{$order->id}")->assertOk()->assertJsonPath('data.confirm_due_at', fn ($v) => is_string($v));
        // Confirming ends the wait.
        $this->act($order, 'confirm', 2)->assertOk()->assertJsonPath('data.confirm_due_at', null);
    }

    public function test_only_orders_past_their_deadline_with_no_answer_are_flagged(): void
    {
        $late = $this->waiting(['confirm_due_at' => now()->subHour()]);
        $notYet = $this->waiting(['confirm_due_at' => now()->addDay()]);
        $confirmed = $this->waiting(['fulfilment_state' => 'completed', 'confirm_due_at' => now()->subDay()]);
        $reported = $this->waiting(['confirm_due_at' => now()->subDay()]);
        $this->openDispute($reported);
        $other = $this->waiting(['confirm_due_at' => now()->subDay(), 'attention' => 'refund_due']);

        $this->assertSame(1, app(FlagSilentBuyers::class)->handle());

        $this->assertSame('buyer_silent', $late->fresh()->attention);
        $this->assertNull($notYet->fresh()->attention);
        $this->assertNull($confirmed->fresh()->attention);
        $this->assertNull($reported->fresh()->attention);
        $this->assertSame('refund_due', $other->fresh()->attention);
        $this->assertSame('held', $late->fresh()->funds_state->value, 'Flagging never releases money.');
        $this->assertSame(1, $late->events()->where('domain', 'attention')->where('to_state', 'buyer_silent')->count());

        // Running it again changes nothing.
        $this->assertSame(0, app(FlagSilentBuyers::class)->handle());

        Sanctum::actingAs($this->buyer);
        $this->getJson("/api/v1/orders/{$late->id}")->assertJsonPath('data.buyer_response_overdue', true);
    }

    public function test_the_command_runs(): void
    {
        $this->waiting(['confirm_due_at' => now()->subHour()]);
        $this->artisan('whyme:orders-flag-silent')->expectsOutput('1 order(s) flagged for staff.')->assertSuccessful();
    }

    public function test_a_late_confirmation_still_releases_to_the_queue_and_clears_the_flag(): void
    {
        $order = $this->waiting(['confirm_due_at' => now()->subHour()]);
        app(FlagSilentBuyers::class)->handle();

        Sanctum::actingAs($this->buyer);
        $this->act($order->fresh(), 'confirm', 1)->assertOk()
            ->assertJsonPath('data.fulfilment_state', 'completed')
            ->assertJsonPath('data.funds_state', 'release_eligible')
            ->assertJsonPath('data.buyer_response_overdue', false);
        $this->assertNull($order->fresh()->attention);
    }

    public function test_staff_with_payout_approval_send_a_silent_order_to_the_release_queue_with_a_reason(): void
    {
        $order = $this->waiting(['confirm_due_at' => now()->subHour()]);
        app(FlagSilentBuyers::class)->handle();
        $finance = $this->staff('finance');
        $this->actingAs($finance, 'admin');

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertActionVisible('release_without_buyer')
            ->callAction('release_without_buyer', ['reason' => 'short'])
            ->assertHasActionErrors(['reason']);
        $this->assertSame('held', $order->fresh()->funds_state->value);

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->callAction('release_without_buyer', ['reason' => 'Called the buyer twice, no reply. Chat shows pickup was agreed.'])
            ->assertHasNoActionErrors();

        $fresh = $order->fresh();
        $this->assertSame('release_eligible', $fresh->funds_state->value);
        $this->assertSame('completed', $fresh->fulfilment_state->value);
        $this->assertNull($fresh->attention);
        $this->assertTrue($fresh->events()->where('actor_type', 'admin')->where('to_state', 'release_eligible')->where('reason', 'like', 'Called the buyer%')->exists());
        $this->assertTrue(AuditLog::where('action', 'order.released_without_buyer')->exists());
    }

    public function test_it_is_refused_for_staff_without_payout_approval_and_while_a_problem_is_open(): void
    {
        $order = $this->waiting(['confirm_due_at' => now()->subHour()]);
        app(FlagSilentBuyers::class)->handle();

        $this->actingAs($this->staff('support'), 'admin');
        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->assertActionHidden('release_without_buyer');

        $this->openDispute($order);
        $this->actingAs($this->staff('finance'), 'admin');
        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->assertActionHidden('release_without_buyer');

        // And the action itself refuses, even if called directly.
        $this->expectExceptionMessage('dispute_open');
        app(ReleaseWithoutConfirmation::class)->handle($order, $this->staff('finance'), 'A reason that is long enough.');
    }

    /** @param array<string, mixed> $overrides */
    private function waiting(array $overrides = []): Order
    {
        return $this->order($overrides + ['fulfilment_state' => 'completion_submitted']);
    }

    private function openDispute(Order $order): void
    {
        $dispute = new Dispute;
        $dispute->forceFill([
            'order_id' => $order->id, 'active_order_id' => $order->id, 'opened_by' => $this->buyer->id,
            'category' => 'not_delivered', 'state' => 'open', 'description' => 'Nothing arrived at all.', 'amount_kobo' => 1_450_000,
        ])->save();
    }

    private function act(Order $order, string $action, int $version): TestResponse
    {
        return $this->postJson("/api/v1/orders/{$order->id}/$action", ['version' => $version]);
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff '.$role, 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }

    /** @param array<string, mixed> $overrides */
    private function order(array $overrides = []): Order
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
