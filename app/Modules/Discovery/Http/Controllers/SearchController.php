<?php

namespace App\Modules\Discovery\Http\Controllers;

use App\Modules\Catalogue\Enums\ProfileKind;
use App\Modules\Catalogue\Http\Resources\PublicListingResource;
use App\Modules\Catalogue\Http\Resources\PublicProfileResource;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Discovery\Http\Requests\SearchListingsRequest;
use App\Modules\Discovery\Http\Requests\SearchProfilesRequest;
use App\Modules\Discovery\Services\KeywordSearch;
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
        KeywordSearch $search,
        Synonyms $synonyms,
        SearchMisses $misses,
        TaxonomySnapshot $taxonomy,
    ): AnonymousResourceCollection {
        $filters = $request->filters();
        $parsed = SearchQuery::parse((string) $request->validated('q'), $synonyms->map());

        $query = Listing::published()
            ->with(PublicListingResource::WITH)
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

        // Featured items appear in a separate Sponsored slot and are never mixed into the organic score (MON05, UX04, docs/01 §10).
        $sponsored = [];
        if ($results->onFirstPage() && ! $parsed->isEmpty()) {
            $sponsoredQuery = Listing::featured()
                ->with(PublicListingResource::WITH)
                ->matching($filters);
            $search->apply($sponsoredQuery, $parsed);
            $sponsored = PublicListingResource::collection(
                $sponsoredQuery->orderByDesc('featured_until')->limit(4)->get()
            )->resolve($request);
        }

        return PublicListingResource::collection($results)->additional([
            'categories' => $this->matchingCategories($taxonomy, $parsed, $filters['kind']),
            'sponsored' => $sponsored,
        ]);
    }

    /**
     * Search published business and provider profiles by name, description,
     * category and area ("electrician warri"), most relevant first.
     */
    public function profiles(
        SearchProfilesRequest $request,
        KeywordSearch $search,
        Synonyms $synonyms,
        SearchMisses $misses,
        TaxonomySnapshot $taxonomy,
    ): AnonymousResourceCollection {
        $kind = ProfileKind::tryFrom((string) $request->validated('kind'));
        $location = $request->validated('location_id');
        $parsed = SearchQuery::parse((string) $request->validated('q'), $synonyms->map());

        $query = Profile::published()
            ->with(['category', 'location', 'media', 'user.capabilities'])
            ->when($kind, fn ($q) => $q->where('kind', $kind))
            ->when($request->validated('category_id'), fn ($q, $v) => $q->where('category_id', $v))
            ->when($location !== null, fn ($q) => $q->whereIn('location_id', $taxonomy->locationWithDescendants((int) $location)));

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
            $misses->record($parsed->normalised, $kind?->value);
        }

        return PublicProfileResource::collection($results)->additional([
            'categories' => $this->matchingCategories($taxonomy, $parsed, $kind?->categoryType()->value),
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
