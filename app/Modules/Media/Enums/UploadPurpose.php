<?php

namespace App\Modules\Media\Enums;

/**
 * What a file is for. Each purpose has its own types, size limit and the sizes
 * generated from it (DEC12: owner-tunable later; these are the proposed values).
 * Verification documents, CVs and chat attachments join this list in later slices.
 */
enum UploadPurpose: string
{
    case ListingPhoto = 'listing_photo';

    /** Photos a customer adds to a service request: seen only by the customer and the provider. */
    case RequestPhoto = 'request_photo';

    /** A CV document (PDF or DOCX) uploaded by a job seeker: kept on the private disk. */
    case CvDocument = 'cv_document';

    public function isImage(): bool
    {
        return match ($this) {
            self::ListingPhoto, self::RequestPhoto => true,
            self::CvDocument => false,
        };
    }

    /** @return list<string> */
    public function extensions(): array
    {
        return match ($this) {
            self::ListingPhoto, self::RequestPhoto => ['jpg', 'jpeg', 'png', 'webp'],
            self::CvDocument => ['pdf', 'docx'],
        };
    }

    public function maxKilobytes(): int
    {
        return match ($this) {
            self::ListingPhoto, self::RequestPhoto => 8 * 1024,
            self::CvDocument => 5 * 1024,
        };
    }

    /**
     * The sizes generated as WebP. `fit` keeps the whole photo inside the box;
     * `cover` crops to fill it (square grid thumbnails).
     *
     * @return array<string, array{width: int, height: int, mode: 'fit'|'cover', quality: int}>
     */
    public function variants(): array
    {
        return match ($this) {
            self::ListingPhoto, self::RequestPhoto => [
                'large' => ['width' => 1600, 'height' => 1600, 'mode' => 'fit', 'quality' => 80],
                'medium' => ['width' => 800, 'height' => 800, 'mode' => 'fit', 'quality' => 78],
                'thumb' => ['width' => 320, 'height' => 320, 'mode' => 'cover', 'quality' => 75],
            ],
            self::CvDocument => [],
        };
    }

    /**
     * Listing photos keep only the re-encoded sizes: the original, with any EXIF
     * data such as the GPS location it was taken at, is deleted once they exist.
     */
    public function keepsOriginal(): bool
    {
        return match ($this) {
            self::ListingPhoto, self::RequestPhoto => false,
            self::CvDocument => true,
        };
    }
}
