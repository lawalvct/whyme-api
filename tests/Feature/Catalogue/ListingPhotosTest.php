<?php

namespace Tests\Feature\Catalogue;

use App\Modules\Catalogue\Actions\ModerateListing;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Media\Models\Upload;
use App\Modules\Platform\Services\Features;
use App\Modules\Platform\Services\Settings;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ListingPhotosTest extends TestCase
{
    use RefreshDatabase;

    private Category $phones;

    private Location $warri;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, FeatureFlagSeeder::class, SettingSeeder::class]);
        Storage::fake('media_private');
        Storage::fake('media_public');
        $this->phones = Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']]);
        $this->warri = Location::where('slug', 'warri-south')->firstOrFail();
        $this->seller = $this->actingAsSeller();
    }

    public function test_photos_keep_the_order_sent_and_the_owner_sees_private_links(): void
    {
        [$a, $b] = [$this->photo(), $this->photo()];

        $photos = $this->createProduct(['photo_ids' => [$b, $a]])->assertCreated()->json('data.photos');

        $this->assertSame([$b, $a], array_column($photos, 'id'));
        $this->assertFalse($photos[0]['approved']);
        $this->get($photos[0]['urls']['thumb'])->assertOk();
        $this->assertNotNull(Upload::findOrFail($a)->attached_at);
    }

    public function test_only_the_sellers_own_usable_uploads_can_be_attached(): void
    {
        $mine = $this->photo();
        $this->actingAsSeller();
        $theirs = $this->photo();
        Sanctum::actingAs($this->seller);

        $this->createProduct(['photo_ids' => [$mine, $theirs]])
            ->assertStatus(422)
            ->assertJsonPath('code', 'upload_invalid')
            ->assertJsonStructure(['fields' => ['photo_ids']]);
        $this->assertSame(0, Listing::count());
    }

    public function test_a_photo_belongs_to_one_listing(): void
    {
        $photo = $this->photo();
        $this->createProduct(['photo_ids' => [$photo]])->assertCreated();

        $this->createProduct(['title' => 'Another phone', 'photo_ids' => [$photo]])
            ->assertStatus(422)
            ->assertJsonPath('code', 'upload_invalid');
    }

    public function test_the_photo_limit_is_a_setting(): void
    {
        app(Settings::class)->set('listings.max_photos.basic', 2);

        $this->createProduct(['photo_ids' => [$this->photo(), $this->photo(), $this->photo()]])
            ->assertStatus(422)
            ->assertJsonPath('code', 'too_many_photos')
            ->assertJsonPath('limit', 2);
    }

    public function test_submitting_waits_for_photos_that_are_still_processing(): void
    {
        $processing = Upload::create([
            'owner_id' => $this->seller->id, 'purpose' => 'listing_photo', 'mime' => 'image/jpeg',
            'size_bytes' => 1, 'checksum' => str_repeat('0', 64),
        ]);
        $listing = $this->createProduct(['photo_ids' => [$processing->id]])->json('data');

        $this->submit($listing['id'], $listing['version'])
            ->assertStatus(425)
            ->assertJsonPath('code', 'photos_processing')
            ->assertJsonPath('retryable', true);
    }

    public function test_new_photos_need_a_moderator_even_with_review_off(): void
    {
        app(Features::class)->set('listings_require_review', false);
        $listing = $this->createProduct(['photo_ids' => [$this->photo()]])->json('data');

        $this->submit($listing['id'], $listing['version'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.moderation_flags', ['unreviewed_photos']);
        $this->assertSame([], Storage::disk('media_public')->allFiles());

        app(ModerateListing::class)->approve(Listing::findOrFail($listing['id']), $this->moderator());

        $public = $this->getJson("/api/v1/listings/{$listing['id']}")->assertOk()->json('data.photos.0');
        $this->assertSame(['width' => 1200, 'height' => 900], ['width' => $public['width'], 'height' => $public['height']]);
        $this->assertSame(
            Storage::disk('media_public')->url("listings/{$listing['id']}/{$public['id']}/large.webp"),
            $public['urls']['large'],
        );
        $this->assertCount(3, Storage::disk('media_public')->allFiles("listings/{$listing['id']}"));
    }

    public function test_photos_leave_the_public_disk_when_the_listing_is_paused_and_return_on_resume(): void
    {
        app(Features::class)->set('listings_require_review', false);
        $id = $this->publishedWithPhotos(1);
        $this->assertCount(3, Storage::disk('media_public')->allFiles("listings/{$id}"));

        $version = Listing::findOrFail($id)->version;
        $this->postJson("/api/v1/me/listings/{$id}/pause", ['version' => $version])->assertOk();
        $this->assertSame([], Storage::disk('media_public')->allFiles());

        // Already-approved photos don't need another review.
        $this->postJson("/api/v1/me/listings/{$id}/resume", ['version' => $version + 1])
            ->assertOk()
            ->assertJsonPath('data.status', 'published');
        $this->assertCount(3, Storage::disk('media_public')->allFiles("listings/{$id}"));
    }

    public function test_a_photo_taken_off_a_published_listing_is_withdrawn(): void
    {
        app(Features::class)->set('listings_require_review', false);
        $id = $this->publishedWithPhotos(2);
        [$keep, $drop] = Listing::findOrFail($id)->photos->pluck('id')->all();

        $this->patchJson("/api/v1/me/listings/{$id}", ['version' => Listing::findOrFail($id)->version, 'photo_ids' => [$keep]])
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $files = Storage::disk('media_public')->allFiles("listings/{$id}");
        $this->assertCount(3, $files);
        $this->assertSame([], array_filter($files, fn ($f) => str_contains($f, $drop)));
        $this->assertNull(Upload::findOrFail($drop)->attached_at);
    }

    public function test_hiding_a_listing_withdraws_its_photos(): void
    {
        $id = $this->publishedWithPhotos(1);

        app(ModerateListing::class)->hide(Listing::findOrFail($id), $this->moderator(), 'Phone number in photo');

        $this->assertSame([], Storage::disk('media_public')->allFiles());
        $this->getJson("/api/v1/listings/{$id}")->assertNotFound();
    }

    /**
     * A listing published by a moderator, with its photos approved.
     */
    private function publishedWithPhotos(int $count): string
    {
        $ids = array_map(fn () => $this->photo(), range(1, $count));
        $listing = $this->createProduct(['photo_ids' => $ids])->json('data');
        $this->submit($listing['id'], $listing['version'])->assertOk();
        app(ModerateListing::class)->approve(Listing::findOrFail($listing['id']), $this->moderator());

        return $listing['id'];
    }

    private function photo(): string
    {
        return $this->post('/api/v1/uploads', [
            'purpose' => 'listing_photo',
            'file' => UploadedFile::fake()->image('photo.jpg', 1200, 900),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    private function actingAsSeller(): User
    {
        $user = User::factory()->create();
        UserCapability::create([
            'user_id' => $user->id, 'capability' => 'vendor', 'status' => 'active',
            'verification_state' => 'unverified', 'activated_at' => now(),
        ]);
        $user = $user->fresh();
        Sanctum::actingAs($user);

        return $user;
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

    private function submit(string $id, int $version): TestResponse
    {
        return $this->postJson("/api/v1/me/listings/{$id}/submit", ['version' => $version]);
    }

    private function moderator(): Admin
    {
        return Admin::create(['name' => 'Moderator', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
    }
}
