<?php

namespace App\Modules\Media\Services;

use App\Modules\Media\Models\Upload;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Links to files. Private files get short-lived signed links, so an <img> tag or
 * expo-image can load them without auth headers (docs/01 §6.5).
 *
 * Links are signed relative to the path, so they keep working behind Cloudflare
 * and Nginx whatever scheme or host the request arrives with. The expiry is
 * rounded to the hour, so the same link is returned for an hour and image caches
 * on the device and in the browser keep hitting.
 */
class MediaUrls
{
    public const PUBLIC_DISK = 'media_public';

    /**
     * For API resources, which can't take constructor injection. The declared
     * return type also lets the OpenAPI generator see the URL shapes.
     */
    public static function make(): self
    {
        return app(self::class);
    }

    public function signed(Upload $upload, string $variant): ?string
    {
        if (! $upload->isReady() || ! $upload->variantPath($variant)) {
            return null;
        }

        $path = URL::temporarySignedRoute(
            'uploads.variant',
            now()->addHours(2)->startOfHour(),
            ['upload' => $upload->getKey(), 'variant' => $variant],
            absolute: false,
        );

        return url($path);
    }

    /**
     * Signed links to an image's sizes; null until it's processed.
     *
     * @return array{large: string|null, medium: string|null, thumb: string|null}
     */
    public function signedSet(Upload $upload): array
    {
        return [
            'large' => $this->signed($upload, 'large'),
            'medium' => $this->signed($upload, 'medium'),
            'thumb' => $this->signed($upload, 'thumb'),
        ];
    }

    public function public(string $path): string
    {
        return Storage::disk(self::PUBLIC_DISK)->url($path);
    }
}
