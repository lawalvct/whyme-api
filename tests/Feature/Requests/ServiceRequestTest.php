<?php

namespace Tests\Feature\Requests;

use App\Filament\Resources\ServiceRequests\Pages\ListServiceRequests;
use App\Filament\Resources\ServiceRequests\Pages\ViewServiceRequest;
use App\Filament\Resources\ServiceRequests\RelationManagers\EventsRelationManager;
use App\Filament\Resources\ServiceRequests\ServiceRequestResource as AdminServiceRequestResource;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Enums\UploadPurpose;
use App\Modules\Media\Enums\UploadStatus;
use App\Modules\Media\Models\Upload;
use App\Modules\Requests\Actions\ReviewServiceRequest;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Events\ServiceRequestUpdated;
use App\Modules\Requests\Models\ServiceRequest;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Service requests end to end (REQ01–REQ03, JRN02, AT06, AT08, STA01).
 */
class ServiceRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $provider;

    private User $customer;

    private Category $serviceCategory;

    private Location $location;

    private Listing $serviceListing;

    private Profile $providerProfile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            LanguageSeeder::class,
            TaxonomySeeder::class,
            DraftTermsSeeder::class,
            SettingSeeder::class,
            StaffRolesSeeder::class,
        ]);
        Event::fake([ServiceRequestUpdated::class]);

        $this->provider = User::factory()->create(['first_name' => 'Chidi', 'last_name' => 'Nwosu']);
        $this->customer = User::factory()->create(['first_name' => 'Amaka', 'last_name' => 'Eze']);
        $this->serviceCategory = Category::create(['type' => 'service', 'slug' => 'plumbing', 'name' => ['en' => 'Plumbing']]);
        $this->location = Location::where('slug', 'warri-south')->firstOrFail();

        $this->providerProfile = new Profile([
            'user_id' => $this->provider->id,
            'kind' => 'provider',
            'category_id' => $this->serviceCategory->id,
            'location_id' => $this->location->id,
            'display_name' => 'Chidi Master Plumbing',
            'about' => 'Pipe repairs, water heaters and bathroom fittings across Warri.',
        ]);
        $this->providerProfile->status = 'published';
        $this->providerProfile->published_at = now();
        $this->providerProfile->save();

        $this->serviceListing = new Listing([
            'seller_id' => $this->provider->id,
            'kind' => 'service',
            'category_id' => $this->serviceCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Emergency pipe leak repair',
            'description' => 'Fixing burst pipes, leaking taps and kitchen drains.',
            'price_kobo' => 1_500_000,
        ]);
        $this->serviceListing->status = 'published';
        $this->serviceListing->published_at = now();
        $this->serviceListing->save();
    }

    public function test_customer_submits_a_request_with_offline_timestamps_and_replays_are_idempotent(): void
    {
        Sanctum::actingAs($this->customer);

        $clientCreatedAt = now()->subHours(2)->toIso8601String();
        $payload = [
            'listing_id' => $this->serviceListing->id,
            'location_id' => $this->location->id,
            'title' => 'Kitchen sink pipe leaking under cabinet',
            'description' => 'Water drips whenever the tap runs. Need a plumber tomorrow morning.',
            'preferred_date' => now()->addDay()->toDateString(),
            'preferred_time' => 'morning',
            'budget_min_kobo' => 1_000_000,
            'budget_max_kobo' => 2_000_000,
            'client_id' => 'req-offline-1',
            'client_created_at' => $clientCreatedAt,
        ];

        $first = $this->postJson('/api/v1/requests', $payload, ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.role', 'customer')
            ->assertJsonPath('data.other_party.name', 'Chidi Master Plumbing')
            ->assertJsonPath('data.preferred_time', 'morning')
            ->assertJsonPath('data.budget_min_kobo', 1_000_000)
            ->assertJsonPath('data.budget_max_kobo', 2_000_000);

        $id = $first->json('data.id');
        $this->assertStringStartsWith('RQ-', $first->json('data.number'));
        $this->assertNotNull($first->json('data.client_created_at'));
        $this->assertNotNull($first->json('data.submitted_at'));
        $this->assertNotSame($first->json('data.client_created_at'), $first->json('data.submitted_at'));

        // Replaying with a new Idempotency-Key but the same client_id returns the existing request (AT08).
        $this->postJson('/api/v1/requests', $payload, ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()
            ->assertJsonPath('data.id', $id);

        $this->assertSame(1, ServiceRequest::count());
    }

    public function test_customer_can_request_directly_from_a_provider_profile_with_photos(): void
    {
        $photo = $this->makeUpload($this->customer, UploadStatus::Ready);

        Sanctum::actingAs($this->customer);
        $res = $this->postJson('/api/v1/requests', [
            'profile_id' => $this->providerProfile->id,
            'location_id' => $this->location->id,
            'title' => 'Install new water heater',
            'description' => '30L water heater already bought, need wall mounting and piping.',
            'photo_ids' => [$photo->id],
        ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()
            ->assertJsonPath('data.profile.id', $this->providerProfile->id)
            ->assertJsonPath('data.category.id', $this->serviceCategory->id);

        $this->assertCount(1, $res->json('data.photos'));
        $this->assertNotNull($res->json('data.photos.0.urls.thumb'));
    }

    public function test_processing_photos_return_425_retryable_and_roll_back_until_ready(): void
    {
        $photo = $this->makeUpload($this->customer, UploadStatus::Processing);

        Sanctum::actingAs($this->customer);
        $this->postJson('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'location_id' => $this->location->id,
            'title' => 'Broken bathroom tap',
            'description' => 'Tap handle spun loose and water will not shut off completely.',
            'photo_ids' => [$photo->id],
            'client_id' => 'req-photo-wait',
        ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertStatus(425)
            ->assertJsonPath('code', 'photos_processing')
            ->assertJsonPath('retryable', true);

        $this->assertSame(0, ServiceRequest::count());
    }

    public function test_cannot_request_own_service_or_a_product_listing(): void
    {
        Sanctum::actingAs($this->provider);
        $this->postJson('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'location_id' => $this->location->id,
            'title' => 'Self request',
            'description' => 'Trying to request my own service listing.',
        ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertStatus(422)
            ->assertJsonPath('code', 'cannot_request_own_service');

        $productCategory = Category::create(['type' => 'product', 'slug' => 'tools', 'name' => ['en' => 'Tools']]);
        $productListing = new Listing([
            'seller_id' => $this->provider->id,
            'kind' => 'product',
            'category_id' => $productCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Pipe wrench',
            'description' => 'Heavy duty steel pipe wrench.',
            'price_kobo' => 800_000,
            'fulfilment' => ['pickup'],
        ]);
        $productListing->status = 'published';
        $productListing->published_at = now();
        $productListing->save();

        Sanctum::actingAs($this->customer);
        $this->postJson('/api/v1/requests', [
            'listing_id' => $productListing->id,
            'location_id' => $this->location->id,
            'title' => 'Request on a product',
            'description' => 'Trying to send a service request for a product.',
        ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertStatus(422)
            ->assertJsonPath('code', 'request_not_service');
    }

    public function test_content_guard_blocks_phone_numbers_and_holds_uncertain_text_for_moderators(): void
    {
        Sanctum::actingAs($this->customer);

        // Phone number is blocked outright.
        $this->postJson('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'location_id' => $this->location->id,
            'title' => 'Fix leaking pipe',
            'description' => 'Call me on 08031234567 so we can talk outside.',
        ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked')
            ->assertJsonStructure(['fields' => ['description']]);

        // Uncertain text (mentioning whatsapp without a number) is held for staff review.
        $held = $this->postJson('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'location_id' => $this->location->id,
            'title' => 'Fix leaking pipe',
            'description' => 'I saw your work on instagram, need the same shower mixer installed.',
        ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()
            ->assertJsonPath('data.status', 'held')
            ->json('data.id');

        // Provider cannot see a held request yet.
        Sanctum::actingAs($this->provider);
        $this->getJson('/api/v1/me/requests?role=provider')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/requests/{$held}")->assertNotFound();

        // Moderator approves it: now the provider sees it as submitted.
        $admin = Admin::create(['name' => 'Mod', 'email' => 'mod@whyme.test', 'password' => 'secret']);
        $admin->assignRole('moderator');
        app(ReviewServiceRequest::class)->approve(ServiceRequest::findOrFail($held), $admin);

        $this->getJson('/api/v1/me/requests?role=provider')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/requests/{$held}")->assertOk()->assertJsonPath('data.status', 'submitted');
    }

    public function test_full_lifecycle_accept_start_complete_confirm_and_cancel_rules(): void
    {
        Sanctum::actingAs($this->customer);
        $id = $this->postJson('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'location_id' => $this->location->id,
            'title' => 'Replace bathroom mixer tap',
            'description' => 'Hot and cold mixer tap in the main bathroom needs replacing.',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        // Provider sees 1 waiting request in counts.
        Sanctum::actingAs($this->provider);
        $this->getJson('/api/v1/me/requests/counts')
            ->assertOk()
            ->assertJsonPath('data.provider', 1)
            ->assertJsonPath('data.customer', 0);

        // Provider accepts -> starts -> marks complete.
        $this->act($id, 'accept', 1, ['note' => 'I can come at 9am tomorrow.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.version', 2);

        $this->act($id, 'start', 2)
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.version', 3);

        // Once work is in_progress, the customer cannot cancel in-app (plan default #1).
        Sanctum::actingAs($this->customer);
        $this->act($id, 'cancel', 3)
            ->assertStatus(409)
            ->assertJsonPath('code', 'invalid_transition')
            ->assertJsonPath('data.status', 'in_progress');

        // Provider finishes work.
        Sanctum::actingAs($this->provider);
        $this->act($id, 'complete', 3, ['note' => 'New mixer installed and tested for leaks.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completion_submitted')
            ->assertJsonPath('data.version', 4);

        // Customer confirms completion; repeating confirmation is harmless (STA01).
        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/me/requests/counts')
            ->assertOk()
            ->assertJsonPath('data.customer', 1);

        $this->act($id, 'confirm', 4)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.version', 5);

        $this->act($id, 'confirm', 1)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.version', 5);

        $events = $this->getJson("/api/v1/requests/{$id}")->json('data.events');
        $this->assertCount(5, $events);
        $this->assertSame('completed', end($events)['to']);
    }

    public function test_customer_can_cancel_before_work_starts_and_provider_can_decline_with_reason(): void
    {
        Sanctum::actingAs($this->customer);
        $firstId = $this->postJson('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'location_id' => $this->location->id,
            'title' => 'Unblock kitchen drain',
            'description' => 'Sink drains very slowly since yesterday evening.',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        // Customer cancels while submitted.
        $this->act($firstId, 'cancel', 1, ['note' => 'Fixed it with a plunger.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        // Second request: provider declines with a reason.
        $secondId = $this->postJson('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'location_id' => $this->location->id,
            'title' => 'Borehole pump rewiring',
            'description' => 'Submersible pump tripped the breaker and will not start.',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->provider);
        $this->act($secondId, 'decline', 1, ['note' => 'Out of town until Monday, sorry.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'declined');
    }

    public function test_either_side_can_open_chat_linked_to_the_service_request(): void
    {
        Sanctum::actingAs($this->customer);
        $requestId = $this->postJson('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'location_id' => $this->location->id,
            'title' => 'Bathroom tiling leak check',
            'description' => 'Damp wall behind the shower, need inspection.',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        // Provider opens the chat from the service request.
        Sanctum::actingAs($this->provider);
        $convId = $this->postJson('/api/v1/conversations', [
            'subject_type' => 'service_request',
            'subject_id' => $requestId,
        ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()
            ->assertJsonPath('data.subject.type', 'service_request')
            ->assertJsonPath('data.subject.id', $requestId)
            ->json('data.id');

        // Customer opening chat on the same request gets the same conversation.
        Sanctum::actingAs($this->customer);
        $this->postJson('/api/v1/conversations', [
            'subject_type' => 'service_request',
            'subject_id' => $requestId,
        ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()
            ->assertJsonPath('data.id', $convId);
    }

    public function test_staff_console_lists_requests_and_moderators_can_refuse_held_requests(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Sanctum::actingAs($this->customer);
        $heldId = $this->postJson('/api/v1/requests', [
            'listing_id' => $this->serviceListing->id,
            'location_id' => $this->location->id,
            'title' => 'Need plumbing inspection',
            'description' => 'Message me on whatsapp so I can send a video of the leak.',
        ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()
            ->assertJsonPath('data.status', 'held')
            ->json('data.id');

        $record = ServiceRequest::findOrFail($heldId);
        $this->assertSame('1', AdminServiceRequestResource::getNavigationBadge());

        $moderator = Admin::create(['name' => 'Moderator', 'email' => 'mod2@whyme.test', 'password' => 'password']);
        $moderator->assignRole('moderator');
        $this->actingAs($moderator, 'admin');

        Livewire::test(ListServiceRequests::class)
            ->assertCanSeeTableRecords([$record])
            ->callTableAction('reject', $record, data: ['reason' => 'Please do not ask to move to WhatsApp.']);

        $record->refresh();
        $this->assertSame(RequestStatus::Rejected, $record->status);
        $this->assertSame('Please do not ask to move to WhatsApp.', $record->rejection_reason);

        Livewire::test(EventsRelationManager::class, [
            'ownerRecord' => $record,
            'pageClass' => ViewServiceRequest::class,
        ])->assertOk()->assertSee('Please do not ask to move to WhatsApp.');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function act(string $id, string $action, int $version, array $extra = []): TestResponse
    {
        return $this->postJson(
            "/api/v1/requests/{$id}/{$action}",
            ['version' => $version, ...$extra],
            ['Idempotency-Key' => (string) Str::uuid()],
        );
    }

    private function makeUpload(User $owner, UploadStatus $status): Upload
    {
        return Upload::create([
            'owner_id' => $owner->id,
            'purpose' => UploadPurpose::RequestPhoto,
            'status' => $status,
            'mime' => 'image/webp',
            'size_bytes' => 12000,
            'checksum' => str_repeat('a', 64),
            'variants' => $status === UploadStatus::Ready
                ? ['large' => 'uploads/l.webp', 'medium' => 'uploads/m.webp', 'thumb' => 'uploads/t.webp']
                : null,
            'width' => 800,
            'height' => 600,
        ]);
    }
}
