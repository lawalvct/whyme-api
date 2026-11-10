<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use Illuminate\Http\JsonResponse;

/**
 * Every published listing and seller page, for the website's sitemap.xml, so search
 * engines find them. Public data only: the address and when it last changed.
 */
class SitemapController
{
    /** A sitemap file holds at most 50,000 addresses; stay under it per kind. */
    private const LIMIT = 45_000;

    /**
     * Published listings and seller pages: slug and last change, newest first.
     */
    public function index(): JsonResponse
    {
        $entries = fn ($query) => $query->orderByDesc('updated_at')->limit(self::LIMIT)->get(['slug', 'updated_at'])
            ->map(fn ($row) => ['slug' => (string) $row->slug, 'updated_at' => $row->updated_at?->toIso8601String()])
            ->values()
            ->all();

        return response()->json(['data' => [
            /** @var list<array{slug: string, updated_at: string|null}> */
            'listings' => $entries(Listing::published()),
            /** @var list<array{slug: string, updated_at: string|null}> */
            'profiles' => $entries(Profile::published()),
        ]]);
    }
}
