<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Support\Facades\DB;

/**
 * Counts searches that found nothing (docs/01 §10). People sometimes type phone
 * numbers or emails into search, so anything ContentGuard flags isn't stored.
 */
class SearchMisses
{
    public function __construct(private readonly ContentGuard $guard) {}

    public function record(string $normalisedQuery, ?string $kind): void
    {
        if (mb_strlen($normalisedQuery) < 2 || ! $this->guard->scan($normalisedQuery)->isAllowed()) {
            return;
        }

        $now = now();
        DB::table('search_misses')->upsert(
            [[
                'query' => mb_substr($normalisedQuery, 0, 100),
                'kind' => $kind ?? 'any',
                'misses' => 1,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ]],
            ['query', 'kind'],
            ['misses' => DB::raw('misses + 1'), 'last_seen_at' => $now],
        );
    }
}
