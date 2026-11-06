<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\MediaUrls;
use Illuminate\Support\Facades\Storage;

/**
 * Keeps the public disk in step with a listing (docs/01 §6.5, SAF03, SAF06).
 *
 * While a listing is published, its approved photos are copied to the public
 * disk; when it is paused, hidden, rejected, expired or removed, or a photo is
 * taken off it, those copies are deleted. Files on the public disk are never
 * the only copy: the private sizes stay, so this can always be re-run.
 */
class ListingMediaPublisher
{
    public function __construct(private readonly MediaUrls $urls) {}

    /**
     * For API resources, which can't take constructor injection.
     */
    public static function make(): self
    {
        return app(self::class);
    }

    public static function directory(string $listingId): string
    {
        return "listings/{$listingId}";
    }

    public static function path(string $listingId, string $uploadId, string $variant): string
    {
        return self::directory($listingId)."/{$uploadId}/{$variant}.webp";
    }

    public function sync(Listing $listing): void
    {
        $public = Storage::disk(MediaUrls::PUBLIC_DISK);
        $private = Storage::disk(Upload::DISK);
        $directory = self::directory($listing->getKey());
        $wanted = [];

        if ($listing->status === ListingStatus::Published && ! $listing->trashed()) {
            foreach ($listing->photos as $photo) {
                if (! $photo->isPublishable()) {
                    continue;
                }
                foreach ($photo->variants ?? [] as $variant => $source) {
                    $target = self::path($listing->getKey(), $photo->getKey(), $variant);
                    $wanted[$target] = true;
                    if (! $public->exists($target)) {
                        $public->put($target, $private->get($source));
                    }
                }
            }
        }

        if ($wanted === []) {
            $public->deleteDirectory($directory);

            return;
        }

        foreach ($public->allFiles($directory) as $file) {
            if (! isset($wanted[$file])) {
                $public->delete($file);
            }
        }
    }

    /**
     * Public links to the sizes of one photo of a published listing.
     *
     * @return array{large: string, medium: string, thumb: string}
     */
    public function urls(Listing $listing, Upload $photo): array
    {
        $link = fn (string $variant) => $this->urls->public(self::path($listing->getKey(), $photo->getKey(), $variant));

        return [
            'large' => $link('large'),
            'medium' => $link('medium'),
            'thumb' => $link('thumb'),
        ];
    }
}
