<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Http\Resources\TermsResource;
use App\Modules\Identity\Models\TermsVersion;
use Illuminate\Support\Facades\App;

/**
 * The current platform or seller terms, shown before someone accepts them
 * (ACC07, SAF09). In the reader's language when that translation is published,
 * otherwise English (I18N06). The `id` is what activation sends back.
 */
class TermsController
{
    public function __invoke(string $type): TermsResource
    {
        $terms = TermsVersion::published()
            ->where('type', $type)
            ->whereIn('locale', array_unique([App::getLocale(), 'en']))
            ->orderByRaw('locale = ? desc', [App::getLocale()])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->firstOrFail();

        return TermsResource::make($terms);
    }
}
