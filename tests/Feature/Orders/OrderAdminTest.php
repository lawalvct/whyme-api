<?php

namespace Tests\Feature\Orders;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Orders\RelationManagers\EventsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\LedgerEntriesRelationManager;
use App\Filament\Resources\Orders\RelationManagers\PaymentsRelationManager;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Actions\PostTransaction;
use App\Modules\Orders\Models\Order;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Staff see orders, their history, payments and ledger lines (OPS01), read-only.
 */
class OrderAdminTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, StaffRolesSeeder::class, DraftTermsSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $seller = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Okafor']);
        $buyer = User::factory()->create(['first_name' => 'Bisi', 'last_name' => 'Bello']);
        $listing = new Listing([
            'seller_id' => $seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => 'Tecno Spark 20', 'description' => 'Brand new, sealed box.', 'price_kobo' => 1_450_000, 'fulfilment' => ['pickup'],
        ]);
        $listing->status = 'published';
        $listing->published_at = now();
        $listing->save();

        $this->order = new Order;
        $this->order->forceFill([
            'number' => 'WM-TEST2345', 'buyer_id' => $buyer->id, 'seller_id' => $seller->id, 'listing_id' => $listing->id,
            'kind' => 'product', 'title' => 'Tecno Spark 20', 'snapshot' => [], 'quantity' => 1,
            'unit_price_kobo' => 1_450_000, 'subtotal_kobo' => 1_450_000, 'total_kobo' => 1_450_000,
            'fulfilment_method' => 'pickup', 'terms_version_id' => TermsVersion::where('type', 'buyer')->value('id'),
            'fulfilment_state' => 'cancelled', 'funds_state' => 'held', 'paid_at' => now(), 'attention' => 'refund_due',
        ])->save();
        $this->order->logEvent('fulfilment', 'paid', 'cancelled', 'seller', $seller->id, 'Sold out in the shop');
        app(PostTransaction::class)->handle('collection', 'collection:test', [
            'gateway_balance:paystack' => 1_428_250, 'processing_fees' => 21_750, 'customer_funds_held' => -1_450_000,
        ], orderId: $this->order->id);
    }

    public function test_orders_need_the_orders_permission(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin')->get('/admin/orders')->assertForbidden();

        $this->flushSession();
        $this->actingAs($this->staff('support'), 'admin')->get('/admin/orders')->assertOk()->assertSee('WM-TEST2345');
        $this->get(OrderResource::getUrl('view', ['record' => $this->order]))->assertOk()->assertSee('Bisi Bello');
    }

    public function test_staff_can_find_orders_that_need_them_and_read_the_history_payments_and_ledger(): void
    {
        $this->actingAs($this->staff('finance'), 'admin');

        Livewire::test(ListOrders::class)
            ->filterTable('needs_staff')
            ->assertCanSeeTableRecords([$this->order])
            ->searchTable('Bisi')
            ->assertCanSeeTableRecords([$this->order]);

        $page = ['ownerRecord' => $this->order, 'pageClass' => ViewOrder::class];
        Livewire::test(EventsRelationManager::class, $page)->assertOk()->assertSee('Sold out in the shop');
        Livewire::test(PaymentsRelationManager::class, $page)->assertOk();
        Livewire::test(LedgerEntriesRelationManager::class, $page)->assertOk()->assertSee('customer_funds_held');
        $this->assertSame('1', OrderResource::getNavigationBadge());
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
