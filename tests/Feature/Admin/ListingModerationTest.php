<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Listings\Pages\ManageListings;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ListingModerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([StaffRolesSeeder::class, TaxonomySeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_the_queue_shows_pending_listings_and_a_moderator_approves_one(): void
    {
        $moderator = $this->staff('moderator');
        $listing = $this->pendingListing(['moderation_flags' => ['social_app']]);
        $this->actingAs($moderator, 'admin');

        Livewire::test(ManageListings::class)
            ->assertCanSeeTableRecords([$listing])
            ->callTableAction('approve', $listing)
            ->assertHasNoTableActionErrors();

        $this->assertSame(ListingStatus::Published, $listing->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'listing.approved', 'actor_type' => 'admin', 'actor_id' => (string) $moderator->id, 'subject_id' => $listing->id,
        ]);
    }

    public function test_rejecting_needs_a_reason_that_the_seller_sees(): void
    {
        $listing = $this->pendingListing();
        $this->actingAs($this->staff('moderator'), 'admin');

        Livewire::test(ManageListings::class)
            ->callTableAction('reject', $listing, data: ['reason' => ''])
            ->assertHasTableActionErrors(['reason' => 'required']);

        Livewire::test(ManageListings::class)
            ->callTableAction('reject', $listing, data: ['reason' => 'Photos show a phone number.'])
            ->assertHasNoTableActionErrors();

        $listing->refresh();
        $this->assertSame(ListingStatus::Rejected, $listing->status);
        $this->assertSame('Photos show a phone number.', $listing->status_reason);
        $this->assertSame(2, $listing->version);
    }

    public function test_finance_staff_cannot_moderate_listings(): void
    {
        $this->actingAs($this->staff('finance'), 'admin')
            ->get('/admin/listings')
            ->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function pendingListing(array $attributes = []): Listing
    {
        $category = Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']]);
        $listing = new Listing([
            'seller_id' => User::factory()->create()->id,
            'kind' => 'product',
            'category_id' => $category->id,
            'location_id' => Location::where('slug', 'warri-south')->value('id'),
            'title' => 'Tecno Spark 20',
            'description' => 'Brand new, sealed box.',
            'price_kobo' => 15_000_000,
            'fulfilment' => ['pickup'],
        ]);
        $listing->forceFill(['status' => ListingStatus::PendingReview, 'submitted_at' => now(), ...$attributes])->save();

        return $listing;
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
