<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Discovery\Models\SearchSynonym;
use App\Modules\Platform\Support\SearchText;
use Illuminate\Support\Facades\Cache;

/**
 * The admin-managed synonym groups as a lookup: every term points at its whole
 * group, so "ac" finds "air conditioner" and the other way round (docs/01 §10).
 * Cached as a plain array; editing a group clears it.
 */
class Synonyms
{
    private const CACHE_KEY = 'search:synonyms';

    /**
     * @return array<string, list<string>> term => every term in its group
     */
    public function map(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function () {
            $map = [];
            foreach (SearchSynonym::all() as $synonym) {
                $group = $synonym->terms ?? [];
                foreach ($group as $term) {
                    // A term in two groups gets both: groups are added together, not replaced.
                    $map[$term] = array_values(array_unique([...($map[$term] ?? []), ...$group]));
                }
            }

            return $map;
        });
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Lowercase, no diacritics, letters and digits only: the form both the index
     * and queries use, so "Ọkụ!" and "oku" are the same term.
     */
    public static function normalise(string $text): string
    {
        $plain = preg_replace('/[^\p{L}\p{N}]+/u', ' ', SearchText::from($text)) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $plain) ?? '');
    }

    /**
     * @param  array<int, string|null>  $terms
     * @return list<string>
     */
    public static function normaliseAll(array $terms): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (?string $term) => self::normalise((string) $term),
            $terms,
        ))));
    }
}
