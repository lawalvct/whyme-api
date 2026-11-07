<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Discovery\Support\SearchQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Keyword search over a table's `search_text` column (listings, profiles) with
 * MySQL FULLTEXT in boolean mode (docs/01 §10). Words match by prefix ("plumb"
 * finds "plumber"); every unit of the query must match, through the word or one
 * of its synonyms; results are ordered by relevance.
 *
 * Words shorter than the server's full-text minimum ("ac", "tv" when MySQL runs
 * with the default of 3) aren't in the index, so they're matched as whole words
 * with REGEXP instead. Production runs with a minimum of 2.
 *
 * Laravel Scout isn't used yet: this is the same MySQL query without the extra
 * layer. Scout's Meilisearch driver replaces this class if search outgrows MySQL.
 */
class KeywordSearch
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public function apply(Builder $query, SearchQuery $search): void
    {
        $table = $query->getModel()->getTable();
        $column = "{$table}.search_text";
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

            $query->where(function (Builder $unit) use ($column, $indexed, $short) {
                // Terms are letters and digits only (Synonyms::normalise), so they're safe here.
                $unit->whereRaw("{$column} REGEXP ?", ['\\b('.implode('|', $short).')\\b']);
                if ($indexed !== []) {
                    $unit->orWhereFullText($column, implode(' ', $indexed), ['mode' => 'boolean']);
                }
            });
        }

        if ($required !== []) {
            $query->whereFullText($column, implode(' ', $required), ['mode' => 'boolean']);
        }

        if ($scored !== []) {
            $query->select("{$table}.*")
                ->selectRaw("MATCH({$column}) AGAINST (? IN BOOLEAN MODE) AS relevance", [implode(' ', $scored)])
                ->orderByDesc('relevance');
        }
    }
}
