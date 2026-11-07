<?php

namespace App\Modules\Media\Services;

use App\Modules\Media\Contracts\HasPublicMedia;
use App\Modules\Media\Models\Upload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Keeps the public disk in step with listings and profiles (docs/01 §6.5,
 * SAF03, SAF06).
 *
 * While the owner is publicly visible, its approved images are copied to the
 * public disk at `{listings|profiles}/{id}/{upload}/{size}.webp`. When it is
 * paused, hidden, rejected, expired or removed, or an image is taken off it,
 * those copies are deleted. The private sizes stay, so this can always be re-run.
 */
class PublicMedia
{
    public function __construct(private readonly MediaUrls $urls) {}

    /**
     * For API resources, which can't take constructor injection. The declared
     * return type also lets the OpenAPI generator see the URL shapes.
     */
    public static function make(): self
    {
        return app(self::class);
    }

    public static function directory(string $morphType, string $id): string
    {
        return Str::plural($morphType)."/{$id}";
    }

    public function sync(Model&HasPublicMedia $owner): void
    {
        $public = Storage::disk(MediaUrls::PUBLIC_DISK);
        $private = Storage::disk(Upload::DISK);
        $directory = self::directory($owner->getMorphClass(), (string) $owner->getKey());
        $wanted = [];

        if ($owner->mediaIsPublic()) {
            /** @var iterable<Upload> $uploads */
            $uploads = $owner->media()->get();
            foreach ($uploads as $upload) {
                if (! $upload->isPublishable()) {
                    continue;
                }
                foreach ($upload->variants ?? [] as $variant => $source) {
                    $target = "{$directory}/{$upload->getKey()}/{$variant}.webp";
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
     * Public links to the sizes of one approved image of a public owner.
     *
     * @return array{large: string, medium: string, thumb: string}
     */
    public function urls(Model $owner, Upload $upload): array
    {
        $base = self::directory($owner->getMorphClass(), (string) $owner->getKey())."/{$upload->getKey()}";

        return [
            'large' => $this->urls->public("{$base}/large.webp"),
            'medium' => $this->urls->public("{$base}/medium.webp"),
            'thumb' => $this->urls->public("{$base}/thumb.webp"),
        ];
    }
}
