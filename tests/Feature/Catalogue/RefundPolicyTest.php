<?php

namespace Tests\Feature\Catalogue;

use App\Filament\Resources\Listings\Pages\ManageListings;
use App\Modules\Catalogue\Actions\ReviewRefundPolicy;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\RefundPolicy;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Platform\Services\Features;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The seller says whether a listing takes returns; WHY ME staff approve or reject it, and
 * buyers see it only once approved (owner's decision). The listing itself goes live as usual.
 */
class RefundPolicyTest extends TestCase
{
    use RefreshDatabase;

    private Category $phones;

    private Location $warri;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, FeatureFlagSeeder::class, SettingSeeder::class, StaffRolesSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(Features::class)->set('listings_require_review', false);
        $this->phones = Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']]);
        $this->warri = Location::where('slug', 'warri-south')->firstOrFail();

        $this->seller = User::factory()->create();
        UserCapability::create([
            'user_id' => $this->seller->id, 'capability' => 'vendor', 'status' => 'active',
            'verification_state' => 'unverified', 'activated_at' => now(),
        ]);
        Sanctum::actingAs($this->seller->fresh());
    }

    public function test_a_policy_set_on_create_waits_for_staff_and_buyers_see_it_only_once_approved(): void
    {
        $id = $this->createProduct(['refund_policy' => ['accepts_returns' => true, 'return_days' => 7, 'conditions' => 'Unused, in the sealed box.']])
            ->assertCreated()
            ->assertJsonPath('data.refund_policy.accepts_returns', true)
            ->assertJsonPath('data.refund_policy.return_days', 7)
            ->assertJsonPath('data.refund_policy.state', 'pending')
            ->json('data.id');

        // The listing goes live as usual; the policy stays hidden until approved.
        $this->postJson("/api/v1/me/listings/{$id}/submit", ['version' => 1])->assertOk()->assertJsonPath('data.status', 'published');
        $this->getJson("/api/v1/listings/{$id}")->assertOk()->assertJsonPath('data.refund_policy', null);

        $policy = RefundPolicy::where('listing_id', $id)->firstOrFail();
        app(ReviewRefundPolicy::class)->approve($policy, $this->staff('moderator'), $policy->version);

        $this->getJson("/api/v1/listings/{$id}")->assertOk()
            ->assertJsonPath('data.refund_policy.accepts_returns', true)
            ->assertJsonPath('data.refund_policy.return_days', 7)
            ->assertJsonPath('data.refund_policy.conditions', 'Unused, in the sealed box.');
        $this->assertTrue(AuditLog::where('action', 'refund_policy.approved')->exists());
    }

    public function test_changing_an_approved_policy_sends_it_back_for_review_without_unpublishing(): void
    {
        $id = $this->createProduct(['refund_policy' => ['accepts_returns' => false]])->json('data.id');
        $this->postJson("/api/v1/me/listings/{$id}/submit", ['version' => 1])->assertOk();
        $policy = RefundPolicy::where('listing_id', $id)->firstOrFail();
        app(ReviewRefundPolicy::class)->approve($policy, $this->staff('moderator'), $policy->version);
        $this->getJson("/api/v1/listings/{$id}")->assertJsonPath('data.refund_policy.accepts_returns', false);

        $version = Listing::findOrFail($id)->version;
        $this->patchJson("/api/v1/me/listings/{$id}", ['version' => $version, 'refund_policy' => ['accepts_returns' => true, 'return_days' => 3]])
            ->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.refund_policy.state', 'pending');

        // Buyers don't see the unapproved change.
        $this->getJson("/api/v1/listings/{$id}")->assertJsonPath('data.refund_policy', null);

        // Staff decide only the version they read.
        $stale = RefundPolicy::where('listing_id', $id)->firstOrFail();
        try {
            app(ReviewRefundPolicy::class)->approve($stale, $this->staff('moderator'), $stale->version - 1);
            $this->fail('Expected a conflict');
        } catch (ApiException $e) {
            $this->assertSame('conflict', $e->errorCode);
        }
    }

    public function test_return_days_are_required_and_contact_details_refused(): void
    {
        $this->createProduct(['refund_policy' => ['accepts_returns' => true]])
            ->assertUnprocessable()
            ->assertJsonStructure(['fields' => ['refund_policy.return_days']]);
        $this->createProduct(['refund_policy' => ['accepts_returns' => true, 'return_days' => 45]])
            ->assertUnprocessable();
        $this->createProduct(['refund_policy' => ['accepts_returns' => true, 'return_days' => 7, 'conditions' => 'Call me on 0803 123 4567 first.']])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'content_blocked');
        $this->assertSame(0, RefundPolicy::count());
    }

    public function test_staff_see_waiting_policies_and_reject_with_a_reason_the_seller_sees(): void
    {
        $waiting = $this->createProduct(['refund_policy' => ['accepts_returns' => true, 'return_days' => 7]])->json('data.id');
        $this->postJson("/api/v1/me/listings/{$waiting}/submit", ['version' => 1])->assertOk();
        $nothing = $this->createProduct(['title' => 'Infinix Hot 40'])->json('data.id');
        $this->postJson("/api/v1/me/listings/{$nothing}/submit", ['version' => 1])->assertOk();
        // A draft's policy waits until the listing is submitted.
        $draft = $this->createProduct(['title' => 'Itel A70', 'refund_policy' => ['accepts_returns' => false]])->json('data.id');

        $this->actingAs($this->staff('moderator'), 'admin');
        Livewire::test(ManageListings::class)
            ->assertCanSeeTableRecords([Listing::findOrFail($waiting)])
            // Published with no policy waiting: not in the default "needs staff" view.
            ->assertCanNotSeeTableRecords([Listing::findOrFail($nothing), Listing::findOrFail($draft)])
            ->callTableAction('rejectPolicy', Listing::findOrFail($waiting), data: ['reason' => 'Say what condition the item must be in.'])
            ->assertHasNoTableActionErrors();

        $this->getJson("/api/v1/me/listings/{$waiting}")
            ->assertJsonPath('data.refund_policy.state', 'rejected')
            ->assertJsonPath('data.refund_policy.review_note', 'Say what condition the item must be in.');
        $this->getJson("/api/v1/listings/{$waiting}")->assertJsonPath('data.refund_policy', null);
    }

    public function test_finance_staff_cannot_review_policies(): void
    {
        $id = $this->createProduct(['refund_policy' => ['accepts_returns' => false]])->json('data.id');
        $policy = RefundPolicy::where('listing_id', $id)->firstOrFail();

        $this->expectException(ApiException::class);
        app(ReviewRefundPolicy::class)->approve($policy, $this->staff('finance'), $policy->version);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProduct(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/v1/me/listings', array_merge([
            'kind' => 'product',
            'category_id' => $this->phones->id,
            'location_id' => $this->warri->id,
            'title' => 'Tecno Spark 20',
            'description' => 'Brand new, sealed box, one year warranty.',
            'price_kobo' => 15_000_000,
            'quantity' => 3,
            'fulfilment' => ['pickup', 'delivery'],
        ], $overrides));
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff '.$role, 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
