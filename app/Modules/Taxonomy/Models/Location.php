<?php

namespace App\Modules\Taxonomy\Models;

use App\Modules\Taxonomy\Enums\LocationType;
use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A state, LGA or area (LOC01). The pilot is Delta State; areas inside each LGA
 * are added by the owner (DEC03), never guessed by engineering.
 */
#[Fillable(['parent_id', 'type', 'name', 'slug', 'suggested_locale', 'sort', 'is_active'])]
class Location extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'sort' => 0,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'type' => LocationType::class,
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => TaxonomySnapshot::forget());
        static::deleted(fn () => TaxonomySnapshot::forget());
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'parent_id');
    }

    /**
     * @return HasMany<Location, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Location::class, 'parent_id');
    }
}
