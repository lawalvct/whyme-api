<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Trust\Services\ContentGuard;
use App\Modules\Trust\Support\ScanResult;

/**
 * Runs ContentGuard over a listing's public text (SAF02, SAF06). Blocked text is
 * refused field by field with a reason the seller can fix; uncertain text is
 * returned as a hold so the listing goes to human review.
 */
class ListingScreening
{
    private const FIELDS = ['title', 'description', 'availability_note'];

    public function __construct(private readonly ContentGuard $guard) {}

    public function screen(Listing $listing): ScanResult
    {
        $merged = $this->guard->scanFields([]);
        $blockedFields = [];

        foreach (self::FIELDS as $field) {
            $result = $this->guard->scan((string) $listing->{$field});
            if ($result->isBlocked()) {
                $blockedFields[$field] = [__('errors.content_blocked')];
            }
            $merged = $merged->merge($result);
        }

        if ($blockedFields !== []) {
            throw new ApiException('content_blocked', 422, fields: $blockedFields, data: ['reasons' => $merged->reasons]);
        }

        return $merged;
    }
}
