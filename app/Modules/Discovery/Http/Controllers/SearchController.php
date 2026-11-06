<?php

namespace App\Modules\Discovery\Http\Controllers;

use App\Modules\Catalogue\Http\Resources\PublicListingResource;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Discovery\Http\Requests\SearchListingsRequest;
use App\Modules\Discovery\Services\ListingSearch;
use App\Modules\Discovery\Services\SearchMisses;
use App\Modules\Discovery\Services\Synonyms;
use App\Modules\Discovery\Support\SearchQuery;
use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\App;

/**
 * Keyword search (LST02). Online only: offline, the apps search the records
 * already on the device and say so (OFF02).
 */
class SearchController
{
    /**
     * Search published listings, most relevant first. Same filters as browsing.
     * `categories` lists categories whose name matches the words, so the app can
     * offer "See all Plumbers" next to the results. Follow `links.next` for more.
     */
    public function listings(
        SearchListingsRequest $request,
        ListingSearch $search,
        Synonyms $synonyms,
        SearchMisses $misses,
        TaxonomySnapshot $taxonomy,
    ): AnonymousResourceCollection {
        $filters = $request->filters();
        $parsed = SearchQuery::parse((string) $request->validated('q'), $synonyms->map());

        $query = Listing::published()
            ->with(['category', 'location', 'seller', 'photos'])
            ->matching($filters);

        if ($parsed->isEmpty()) {
            $query->whereRaw('1 = 0');
        } else {
            $search->apply($query, $parsed);
        }

        $results = $query
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->simplePaginate(20)
            ->withQueryString();

        if ($results->onFirstPage() && $results->isEmpty()) {
            $misses->record($parsed->normalised, $filters['kind']);
        }

        return PublicListingResource::collection($results)->additional([
            'categories' => $this->matchingCategories($taxonomy, $parsed, $filters['kind']),
        ]);
    }

    /**
     * @return list<array{id: int, slug: string, type: string, name: string}>
     */
    private function matchingCategories(TaxonomySnapshot $taxonomy, SearchQuery $search, ?string $kind): array
    {
        $terms = array_merge(...($search->units ?: [[]]));
        $locale = App::getLocale();
        $matches = [];

        foreach ($taxonomy->get()['categories'] as $category) {
            if (count($matches) === 5) {
                break;
            }
            if ($kind !== null && $category['type'] !== $kind) {
                continue;
            }
            $names = ' '.Synonyms::normalise(implode(' ', array_filter($category['name']))).' ';
            foreach ($terms as $term) {
                if (mb_strlen($term) >= 2 && str_contains($names, ' '.$term)) {
                    $matches[] = [
                        'id' => (int) $category['id'],
                        'slug' => (string) $category['slug'],
                        'type' => (string) $category['type'],
                        'name' => (string) ($category['name'][$locale] ?? null ?: $category['name']['en']),
                    ];
                    break;
                }
            }
        }

        return $matches;
    }
}
