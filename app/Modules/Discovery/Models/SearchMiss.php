<?php

namespace App\Modules\Discovery\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * A search that found nothing, counted per normalised query (docs/01 §10).
 * Staff read these to add synonyms and categories. Kept for 90 days after it
 * was last searched.
 */
class SearchMiss extends Model
{
    use Prunable;

    public const RETENTION_DAYS = 90;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'misses' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * @return Builder<SearchMiss>
     */
    public function prunable(): Builder
    {
        return static::where('last_seen_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
