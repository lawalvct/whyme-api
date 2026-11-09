<?php

namespace Tests\Feature\Platform;

use App\Filament\Pages\PlatformDecisions;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Platform\Services\Features;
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
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The owner's decisions page (MON06): super-admin only, values converted to how they are
 * stored, every change audited, and commission applied to new orders only.
 */
class PlatformDecisionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, StaffRolesSeeder::class, FeatureFlagSeeder::class, SettingSeeder::class, DraftTermsSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_only_the_super_admin_can_open_it(): void
    {
        $this->actingAs($this->staff('finance'), 'admin')->get('/admin/platform-decisions')->assertForbidden();

        // Even staff given the settings permission directly can't: these decisions are the owner's.
        $this->flushSession();
        $manager = $this->staff('support');
        $manager->givePermissionTo(Permission::findByName('settings.manage', 'admin'));
        $this->actingAs($manager, 'admin')->get('/admin/platform-decisions')->assertForbidden();

        $this->flushSession();
        $this->actingAs($this->staff('super-admin'), 'admin')->get('/admin/platform-decisions')
            ->assertOk()
            ->assertSee('Commission on each sale')
            ->assertSee('Second approver needed above');
    }

    public function test_saving_stores_kobo_and_basis_points_and_audits_each_change(): void
    {
        $owner = $this->staff('super-admin');
        $this->actingAs($owner, 'admin');

        Livewire::test(PlatformDecisions::class)
            ->assertSet('data.commission_percent', 0)
            ->assertSet('data.second_approval_above_naira', 500000)
            ->assertSet('data.daily_second_approval_above_naira', 500000)
            ->fillForm([
                'commission_percent' => 7.5,
                'second_approval_above_naira' => 200000,
                'daily_second_approval_above_naira' => 1000000,
                'cooling_off_hours' => 48,
                'listing_cap_product' => 10,
                'support_contact' => 'support@whyme.example',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = app(Settings::class);
        $this->assertSame(750, $settings->get('orders.commission_bps'));
        $this->assertSame(20_000_000, $settings->get('payouts.second_approval_above_kobo'));
        $this->assertSame(100_000_000, $settings->get('payouts.daily_second_approval_above_kobo'));
        $this->assertSame(48, $settings->get('payouts.cooling_off_hours'));
        $this->assertSame(10, $settings->get('listings.cap.basic.product'));
        $this->assertSame('support@whyme.example', $settings->get('support.contact'));
        $this->assertSame(6, AuditLog::where('action', 'setting.changed')->where('actor_id', $owner->id)->count(), 'Only what changed is recorded.');

        $change = AuditLog::where('action', 'setting.changed')->get()->first(fn (AuditLog $l) => isset($l->new_values['orders.commission_bps']));
        $this->assertSame(['orders.commission_bps' => 0], $change->old_values);

        // Out-of-range values are refused.
        Livewire::test(PlatformDecisions::class)
            ->fillForm(['commission_percent' => 80, 'min_version_android' => 'latest'])
            ->call('save')
            ->assertHasFormErrors(['commission_percent', 'min_version_android']);
        $this->assertSame(750, $settings->get('orders.commission_bps'));
    }

    public function test_commission_applies_to_orders_placed_after_the_change(): void
    {
        app(Features::class)->set('protected_checkout_enabled', true);
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = new Listing([
            'seller_id' => $seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => 'Tecno Spark 20', 'description' => 'Brand new, sealed box.', 'price_kobo' => 1_450_000, 'fulfilment' => ['pickup'],
        ]);
        $listing->status = 'published';
        $listing->published_at = now();
        $listing->save();
        Sanctum::actingAs($buyer);
        $place = fn () => Order::findOrFail($this->postJson('/api/v1/orders', [
            'listing_id' => $listing->id, 'quantity' => 2, 'fulfilment_method' => 'pickup', 'accept_terms' => true,
        ])->assertCreated()->json('data.id'));

        $before = $place();
        app(Settings::class)->set('orders.commission_bps', 500); // 5%
        $after = $place();

        $this->assertSame(0, $before->commission_kobo);
        $this->assertSame(145_000, $after->commission_kobo); // 5% of ₦29,000
        $this->assertSame(2_900_000, $after->total_kobo, 'The buyer pays the same: commission comes out of the seller\'s share.');
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff '.$role, 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
