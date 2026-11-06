<?php

namespace App\Modules\Taxonomy\Http\Controllers;

use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Categories and locations for the apps' offline cache. Unchanged data returns
 * 304 Not Modified, so a refresh costs almost nothing on mobile data (NFR01).
 */
class TaxonomyController
{
    public function __invoke(Request $request, TaxonomySnapshot $taxonomy): JsonResponse|Response
    {
        $snapshot = $taxonomy->get();
        $etag = '"'.$snapshot['version'].'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'public, max-age=300'];

        if (in_array($etag, $request->getETags(), true)) {
            return response()->noContent(304, $headers);
        }

        return response()->json(['data' => $snapshot], 200, $headers);
    }
}
