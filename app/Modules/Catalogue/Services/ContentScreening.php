<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Trust\Services\ContentGuard;
use App\Modules\Trust\Support\ScanResult;
use Illuminate\Database\Eloquent\Model;

/**
 * Runs ContentGuard over the public text of a listing or profile (SAF02,
 * SAF06). Blocked text is refused field by field with a reason the owner can
 * fix; uncertain text is returned as a hold so it goes to human review.
 */
class ContentScreening
{
    public const LISTING_FIELDS = ['title', 'description', 'availability_note'];

    public const PROFILE_FIELDS = ['display_name', 'about', 'rate_note', 'availability_note'];

    public function __construct(private readonly ContentGuard $guard) {}

    /**
     * @param  list<string>  $fields
     */
    public function screen(Model $model, array $fields = self::LISTING_FIELDS): ScanResult
    {
        $merged = $this->guard->scanFields([]);
        $blockedFields = [];

        foreach ($fields as $field) {
            $result = $this->guard->scan((string) $model->getAttribute($field));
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
