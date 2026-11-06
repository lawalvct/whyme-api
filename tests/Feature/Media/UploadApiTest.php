<?php

namespace Tests\Feature\Media;

use App\Modules\Identity\Models\User;
use App\Modules\Media\Enums\UploadPurpose;
use App\Modules\Media\Jobs\ProcessUpload;
use App\Modules\Media\Models\Upload;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UploadApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, FeatureFlagSeeder::class, SettingSeeder::class]);
        Storage::fake('media_private');
        Storage::fake('media_public');
    }

    public function test_a_photo_is_quarantined_then_resized_to_webp(): void
    {
        $user = $this->signIn();

        $id = $this->upload(UploadedFile::fake()->image('my house at 12 Okpe Road.jpg', 2000, 1500))
            ->assertCreated()
            ->assertJsonPath('data.purpose', 'listing_photo')
            ->json('data.id');

        $upload = Upload::findOrFail($id);
        $this->assertSame('ready', $upload->status->value);
        $this->assertSame([1600, 1200], [$upload->width, $upload->height]);
        $this->assertSame($user->id, $upload->owner_id);

        // Only the WebP sizes are kept: the original (and its EXIF data) is gone,
        // and nothing reached the public disk.
        $disk = Storage::disk('media_private');
        $this->assertNull($upload->original_path);
        $this->assertEqualsCanonicalizing(['large', 'medium', 'thumb'], array_keys($upload->variants));
        $this->assertCount(3, $disk->allFiles($upload->directory()));
        $this->assertSame([], Storage::disk('media_public')->allFiles());

        $this->assertImage($disk->get($upload->variants['large']), 1600, 1200);
        $this->assertImage($disk->get($upload->variants['medium']), 800, 600);
        $this->assertImage($disk->get($upload->variants['thumb']), 320, 320);

        // The client's file name is never stored.
        $this->assertStringNotContainsString('Okpe', json_encode($upload->getAttributes()));
    }

    public function test_the_owner_gets_signed_links_and_unsigned_ones_are_refused(): void
    {
        $this->signIn();
        $id = $this->upload()->json('data.id');

        $thumb = $this->getJson("/api/v1/me/uploads/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->json('data.urls.thumb');

        $this->get($thumb)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->get(strtok($thumb, '?'))->assertForbidden();
        $this->get(str_replace('/thumb?', '/large?', $thumb))->assertForbidden();
    }

    public function test_another_users_upload_is_not_found(): void
    {
        $this->signIn();
        $id = $this->upload()->json('data.id');

        $this->signIn();
        $this->getJson("/api/v1/me/uploads/{$id}")->assertNotFound();
    }

    public function test_an_offline_upload_sent_twice_is_stored_once(): void
    {
        $this->signIn();

        $first = $this->upload(clientId: 'local-photo-001')->assertCreated()->json('data.id');
        $second = $this->upload(clientId: 'local-photo-001')->assertOk()->json('data.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, Upload::count());
    }

    public function test_files_that_are_not_suitable_photos_are_refused(): void
    {
        $this->signIn();

        $this->upload(UploadedFile::fake()->create('menu.pdf', 100, 'application/pdf'))
            ->assertStatus(422)->assertJsonStructure(['fields' => ['file']]);
        $this->upload(UploadedFile::fake()->image('tiny.jpg', 200, 200))
            ->assertStatus(422)->assertJsonStructure(['fields' => ['file']]);
        $this->upload(UploadedFile::fake()->image('huge.jpg', 7000, 300))
            ->assertStatus(422)->assertJsonStructure(['fields' => ['file']]);
        $this->postJson('/api/v1/uploads', ['purpose' => 'cv'])
            ->assertStatus(422)->assertJsonStructure(['fields' => ['purpose', 'file']]);

        $this->assertSame(0, Upload::count());
    }

    public function test_a_file_that_does_not_decode_is_rejected_and_deleted(): void
    {
        $user = $this->signIn();
        $upload = Upload::create([
            'owner_id' => $user->id, 'purpose' => UploadPurpose::ListingPhoto, 'mime' => 'image/jpeg',
            'size_bytes' => 9, 'checksum' => str_repeat('0', 64),
        ]);
        $upload->update(['original_path' => $upload->directory().'/original.jpg']);
        Storage::disk('media_private')->put($upload->original_path, 'not a jpg');

        (new ProcessUpload($upload->id))->handle();

        $upload->refresh();
        $this->assertSame('rejected', $upload->status->value);
        $this->assertSame('unreadable_image', $upload->rejection_reason);
        $this->assertSame([], Storage::disk('media_private')->allFiles());
    }

    public function test_unattached_uploads_are_pruned_with_their_files(): void
    {
        $this->signIn();
        $orphan = Upload::findOrFail($this->upload()->json('data.id'));
        $kept = Upload::findOrFail($this->upload()->json('data.id'));
        $recent = Upload::findOrFail($this->upload()->json('data.id'));

        Upload::whereKey([$orphan->id, $kept->id])->update(['created_at' => now()->subDays(Upload::RETENTION_DAYS + 1)]);
        $kept->forceFill(['attached_at' => now()])->save();

        $this->artisan('model:prune', ['--model' => [Upload::class]])->assertSuccessful();

        $this->assertNull(Upload::find($orphan->id));
        $this->assertSame([], Storage::disk('media_private')->allFiles($orphan->directory()));
        $this->assertNotNull(Upload::find($kept->id));
        $this->assertNotNull(Upload::find($recent->id));
    }

    private function signIn(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    private function upload(?UploadedFile $file = null, ?string $clientId = null): TestResponse
    {
        return $this->post('/api/v1/uploads', array_filter([
            'purpose' => 'listing_photo',
            'client_id' => $clientId,
            'file' => $file ?? UploadedFile::fake()->image('photo.jpg', 1200, 900),
        ]), ['Accept' => 'application/json']);
    }

    private function assertImage(string $bytes, int $width, int $height): void
    {
        $info = getimagesizefromstring($bytes);
        $this->assertSame(['image/webp', $width, $height], [$info['mime'], $info[0], $info[1]]);
    }
}
