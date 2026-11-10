<?php

namespace Tests\Feature\Catalogue;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\SavedListing;
use App\Modules\Identity\Models\User;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Saved items (AT05): private to the person, idempotent so the offline queue can resend,
 * and a listing that is taken down disappears from the list instead of coming back.
 */
class SavedListingTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, FeatureFlagSeeder::class, SettingSeeder::class]);
        $this->buyer = User::factory()->create();
        $this->seller = User::factory()->create();
    }

    public function test_saving_twice_keeps_one_and_the_list_is_newest_first(): void
    {
        $phone = $this->listing('Infinix Hot 40i');
        $bank = $this->listing('Oraimo power bank');
        Sanctum::actingAs($this->buyer);

        $this->putJson("/api/v1/me/saved/{$phone->id}")->assertOk()->assertJsonPath('data.saved', true);
        $this->putJson("/api/v1/me/saved/{$phone->id}")->assertOk();
        $this->travel(1)->minutes();
        $this->putJson('/api/v1/me/saved/'.strtoupper($bank->id))->assertOk();
        $this->assertSame(2, SavedListing::count());

        $this->getJson('/api/v1/me/saved')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $bank->id)
            ->assertJsonPath('data.1.slug', 'infinix-hot-40i');
    }

    public function test_unsaving_is_safe_to_repeat(): void
    {
        $phone = $this->listing('Infinix Hot 40i');
        Sanctum::actingAs($this->buyer);
        $this->putJson("/api/v1/me/saved/{$phone->id}")->assertOk();

        $this->deleteJson("/api/v1/me/saved/{$phone->id}")->assertOk()->assertJsonPath('data.saved', false);
        $this->deleteJson("/api/v1/me/saved/{$phone->id}")->assertOk();
        $this->getJson('/api/v1/me/saved')->assertJsonCount(0, 'data');
    }

    public function test_a_listing_taken_down_disappears_from_saved_items(): void
    {
        $phone = $this->listing('Infinix Hot 40i');
        Sanctum::actingAs($this->buyer);
        $this->putJson("/api/v1/me/saved/{$phone->id}")->assertOk();

        $phone->forceFill(['status' => 'paused'])->save();
        $this->getJson('/api/v1/me/saved')->assertJsonCount(0, 'data');

        // Only published listings can be saved, and it can still be removed.
        $this->putJson("/api/v1/me/saved/{$phone->id}")->assertNotFound();
        $this->deleteJson("/api/v1/me/saved/{$phone->id}")->assertOk();
        $this->assertSame(0, SavedListing::count());
    }

    public function test_saved_items_are_private(): void
    {
        $phone = $this->listing('Infinix Hot 40i');
        Sanctum::actingAs($this->buyer);
        $this->putJson("/api/v1/me/saved/{$phone->id}")->assertOk();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/me/saved')->assertOk()->assertJsonCount(0, 'data');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me/saved')->assertUnauthorized();
    }

    private function listing(string $title): Listing
    {
        $listing = new Listing([
            'seller_id' => $this->seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'c-'.uniqid(), 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => $title, 'description' => 'Brand new, sealed box.', 'price_kobo' => 9_800_000, 'quantity' => 2, 'fulfilment' => ['pickup'],
        ]);
        $listing->status = 'published';
        $listing->published_at = now();
        $listing->save();

        return $listing;
    }
}
