<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Discovery\Support\SearchQuery;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keyword search over published listings with MySQL FULLTEXT in boolean mode
 * (docs/01 §10). Words match by prefix ("plumb" finds "plumber"); every unit
 * of the query must match, through the word or one of its synonyms; results
 * are ordered by relevance.
 *
 * Words shorter than the server's full-text minimum ("ac", "tv" when MySQL runs
 * with the default of 3) aren't in the index, so they're matched as whole words
 * with REGEXP instead. Production runs with a minimum of 2.
 *
 * Laravel Scout isn't used yet: this is the same MySQL query without the extra
 * layer. Scout's Meilisearch driver replaces this class if search outgrows MySQL.
 */
class ListingSearch
{
    /**
     * @param  Builder<Listing>  $query
     */
    public function apply(Builder $query, SearchQuery $search): void
    {
        $minimum = (int) config('whyme.search.min_token_size', 3);
        $required = [];
        $scored = [];

        foreach ($search->units as $alternatives) {
            $indexed = [];
            $short = [];
            foreach ($alternatives as $term) {
                if (str_contains($term, ' ')) {
                    $indexed[] = '"'.$term.'"';
                } elseif (mb_strlen($term) >= $minimum) {
                    $indexed[] = $term.'*';
                } else {
                    $short[] = $term;
                }
            }
            $scored = [...$scored, ...$indexed];

            if ($short === []) {
                $required[] = '+('.implode(' ', $indexed).')';

                continue;
            }

            $query->where(function (Builder $unit) use ($indexed, $short) {
                // Terms are letters and digits only (Synonyms::normalise), so they're safe here.
                $unit->whereRaw('listings.search_text REGEXP ?', ['\\b('.implode('|', $short).')\\b']);
                if ($indexed !== []) {
                    $unit->orWhereFullText('listings.search_text', implode(' ', $indexed), ['mode' => 'boolean']);
                }
            });
        }

        if ($required !== []) {
            $query->whereFullText('listings.search_text', implode(' ', $required), ['mode' => 'boolean']);
        }

        if ($scored !== []) {
            $query->select('listings.*')
                ->selectRaw('MATCH(listings.search_text) AGAINST (? IN BOOLEAN MODE) AS relevance', [implode(' ', $scored)])
                ->orderByDesc('relevance');
        }
    }
}
