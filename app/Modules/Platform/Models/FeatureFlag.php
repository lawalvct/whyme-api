<?php

namespace App\Modules\Platform\Models;

use App\Modules\Platform\Services\Features;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

#[Fillable(['key', 'enabled', 'is_public', 'description'])]
class FeatureFlag extends Model
{
    /** A switch flipped in the admin console applies on the next request, not after the cache expires. */
    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(Features::CACHE_KEY));
        static::deleted(fn () => Cache::forget(Features::CACHE_KEY));
    }

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'is_public' => 'boolean',
        ];
    }
}
