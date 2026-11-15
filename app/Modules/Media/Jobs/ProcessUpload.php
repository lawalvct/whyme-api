<?php

namespace App\Modules\Media\Jobs;

use App\Modules\Media\Enums\UploadPurpose;
use App\Modules\Media\Enums\UploadStatus;
use App\Modules\Media\Events\UploadProcessed;
use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\DocumentTextExtractor;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Image\Image;
use Illuminate\Image\ImageException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Image as Images;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Turns a quarantined original into WebP sizes (docs/01 §6.5).
 *
 * Decoding and re-encoding is the safety step: only pixels survive, so EXIF data
 * (GPS location, device serials) and anything smuggled inside the file are gone.
 * A file that won't decode as an image is rejected, never published. Disk errors
 * are thrown instead, so the queue retries them.
 */
class ProcessUpload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 120;

    public function __construct(public readonly string $uploadId)
    {
        $this->onQueue('media');
    }

    public function handle(): void
    {
        $upload = Upload::find($this->uploadId);
        if (! $upload || $upload->status !== UploadStatus::Processing || ! $upload->original_path) {
            return;
        }

        $disk = Storage::disk(Upload::DISK);
        $original = $disk->get($upload->original_path);

        if (! $upload->purpose->isImage()) {
            $this->processDocument($upload, (string) $original);

            return;
        }

        try {
            $rendered = $this->render($upload->purpose, $original);
        } catch (ImageException $e) {
            $this->reject($upload, 'unreadable_image', $e);

            return;
        }

        $variants = [];
        foreach ($rendered as $name => $bytes) {
            $path = $upload->directory()."/{$name}.webp";
            $disk->put($path, $bytes);
            $variants[$name] = $path;
        }

        $keepOriginal = $upload->purpose->keepsOriginal();
        if (! $keepOriginal) {
            $disk->delete($upload->original_path);
        }

        // Clients use the size of the largest copy to reserve space before it loads.
        $size = getimagesizefromstring(reset($rendered)) ?: [null, null];

        $upload->forceFill([
            'status' => UploadStatus::Ready,
            'variants' => $variants,
            'width' => $size[0],
            'height' => $size[1],
            'original_path' => $keepOriginal ? $upload->original_path : null,
        ])->save();

        UploadProcessed::dispatch($upload);
    }

    private function processDocument(Upload $upload, string $original): void
    {
        try {
            $text = app(DocumentTextExtractor::class)->extract($original);
        } catch (RuntimeException $e) {
            $this->reject($upload, 'unreadable_document', $e);

            return;
        }

        $scan = app(ContentGuard::class)->scan($text);
        if ($scan->isBlocked()) {
            $this->reject($upload, 'content_blocked', null);

            return;
        }

        $upload->forceFill([
            'status' => UploadStatus::Ready,
            'variants' => [],
        ])->save();

        UploadProcessed::dispatch($upload);
    }

    /**
     * Retries are spent (a file that crashes the decoder, or memory ran out).
     */
    public function failed(?Throwable $e): void
    {
        $upload = Upload::find($this->uploadId);
        if ($upload && $upload->status === UploadStatus::Processing) {
            $this->reject($upload, 'processing_failed', $e);
        }
    }

    /**
     * The first (largest) size is made from the oriented original; the smaller
     * ones from that copy, which is far cheaper than decoding the original again.
     *
     * @return array<string, string> size name => WebP bytes
     */
    private function render(UploadPurpose $purpose, string $original): array
    {
        $rendered = [];
        $master = null;

        foreach ($purpose->variants() as $name => $spec) {
            $image = $master === null ? Images::fromBytes($original)->orient() : Images::fromBytes($master);
            $image = $this->resize($image, $spec)->toWebp()->quality($spec['quality']);
            $rendered[$name] = $image->toBytes();
            $master ??= $rendered[$name];
        }

        return $rendered;
    }

    /**
     * @param  array{width: int, height: int, mode: 'fit'|'cover', quality: int}  $spec
     */
    private function resize(Image $image, array $spec): Image
    {
        return $spec['mode'] === 'cover'
            ? $image->cover($spec['width'], $spec['height'])
            : $image->scale($spec['width'], $spec['height']);
    }

    private function reject(Upload $upload, string $reason, ?Throwable $e): void
    {
        Log::warning('Upload rejected', ['upload_id' => $upload->id, 'reason' => $reason, 'error' => $e?->getMessage()]);

        $upload->deleteFiles();
        $upload->forceFill([
            'status' => UploadStatus::Rejected,
            'rejection_reason' => $reason,
            'original_path' => null,
            'variants' => null,
        ])->save();

        UploadProcessed::dispatch($upload);
    }
}
