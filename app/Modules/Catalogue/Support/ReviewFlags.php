<?php

namespace App\Modules\Catalogue\Support;

use App\Modules\Trust\Support\ScanResult;

/**
 * Why a listing is in the review queue, shown to moderators: ContentGuard's
 * reasons plus `unreviewed_photos` when it has photos nobody has looked at yet.
 */
final class ReviewFlags
{
    /**
     * @return list<string>|null
     */
    public static function from(ScanResult $scan, bool $unreviewedPhotos): ?array
    {
        $flags = $scan->reasons;
        if ($unreviewedPhotos) {
            $flags[] = 'unreviewed_photos';
        }

        return $flags === [] ? null : array_values(array_unique($flags));
    }
}
