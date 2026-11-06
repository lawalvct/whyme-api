<?php

namespace App\Modules\Taxonomy\Services;

use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Illuminate\Support\Facades\Cache;

/**
 * Active categories and locations in every language, for the apps to keep offline
 * so that switching language without a connection still works (docs/03 §2).
 * Cached as plain arrays (Laravel won't unserialize objects from the cache).
 */
class TaxonomySnapshot
{
    private const CACHE_KEY = 'taxonomy:snapshot';

    /**
     * @return array{version: string, categories: list<array<string, mixed>>, locations: list<array<string, mixed>>}
     */
    public function get(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function () {
            $categories = Category::where('is_active', true)
                ->orderBy('type')->orderBy('sort')->orderBy('id')
                ->get()
                ->map(fn (Category $c) => [
                    'id' => $c->id,
                    'parent_id' => $c->parent_id,
                    'type' => $c->type->value,
                    'slug' => $c->slug,
                    'name' => ['en' => $c->name['en'] ?? $c->slug, 'ig' => ($c->name['ig'] ?? null) ?: null],
                    'icon' => $c->icon,
                    'sort' => $c->sort,
                ])->values()->all();

            $locations = Location::where('is_active', true)
                ->orderBy('sort')->orderBy('name')
                ->get()
                ->map(fn (Location $l) => [
                    'id' => $l->id,
                    'parent_id' => $l->parent_id,
                    'type' => $l->type->value,
                    'name' => $l->name,
                    'slug' => $l->slug,
                    'suggested_locale' => $l->suggested_locale,
                ])->values()->all();

            return [
                'version' => sha1(json_encode([$categories, $locations], JSON_THROW_ON_ERROR)),
                'categories' => $categories,
                'locations' => $locations,
            ];
        });
    }

    /**
     * The location and every active location inside it (state → LGAs → areas).
     * An unknown or inactive ID returns just itself, so the filter finds nothing
     * rather than everything.
     *
     * @return list<int>
     */
    public function locationWithDescendants(int $id): array
    {
        $children = [];
        foreach ($this->get()['locations'] as $location) {
            if ($location['parent_id'] !== null) {
                $children[(int) $location['parent_id']][] = (int) $location['id'];
            }
        }

        $ids = [$id];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($children[$ids[$i]] ?? [] as $child) {
                $ids[] = $child;
            }
        }

        return $ids;
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
