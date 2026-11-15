<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Jobs\Models\SeekerProfile;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Trust\Enums\ScanVerdict;
use App\Modules\Trust\Services\ContentGuard;
use App\Modules\Trust\Support\ScanResult;

/**
 * Screens seeker profile fields with ContentGuard so phone numbers, emails,
 * links and bank details cannot be saved or rendered into a generated CV
 * (SAF02, DEC18, JOB02).
 */
class SeekerContentScreening
{
    public function __construct(private readonly ContentGuard $guard) {}

    public function screen(SeekerProfile $profile): ScanResult
    {
        $merged = new ScanResult(ScanVerdict::Allow);
        $blockedFields = [];

        foreach (['headline', 'bio'] as $field) {
            $result = $this->guard->scan((string) $profile->getAttribute($field));
            if ($result->isBlocked()) {
                $blockedFields[$field] = [__('errors.content_blocked')];
            }
            $merged = $merged->merge($result);
        }

        $skills = is_array($profile->skills) ? $profile->skills : [];
        foreach ($skills as $skill) {
            $result = $this->guard->scan((string) $skill);
            if ($result->isBlocked()) {
                $blockedFields['skills'] = [__('errors.content_blocked')];
            }
            $merged = $merged->merge($result);
        }

        $experience = is_array($profile->experience) ? $profile->experience : [];
        foreach ($experience as $item) {
            if (! is_array($item)) {
                continue;
            }
            $text = implode(' ', array_filter([
                $item['role'] ?? null,
                $item['company'] ?? null,
                $item['period'] ?? null,
                $item['summary'] ?? null,
            ]));
            $result = $this->guard->scan($text);
            if ($result->isBlocked()) {
                $blockedFields['experience'] = [__('errors.content_blocked')];
            }
            $merged = $merged->merge($result);
        }

        $education = is_array($profile->education) ? $profile->education : [];
        foreach ($education as $item) {
            if (! is_array($item)) {
                continue;
            }
            $text = implode(' ', array_filter([
                $item['qualification'] ?? null,
                $item['institution'] ?? null,
                $item['year'] ?? null,
            ]));
            $result = $this->guard->scan($text);
            if ($result->isBlocked()) {
                $blockedFields['education'] = [__('errors.content_blocked')];
            }
            $merged = $merged->merge($result);
        }

        if ($blockedFields !== []) {
            throw new ApiException('content_blocked', 422, fields: $blockedFields, data: ['reasons' => $merged->reasons]);
        }

        return $merged;
    }
}
