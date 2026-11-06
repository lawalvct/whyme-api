<?php

namespace App\Modules\Taxonomy\Models;

use App\Modules\Taxonomy\Enums\CategoryType;
use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A product, service or job category. `name` holds every language,
 * e.g. {"en": "Plumber", "ig": "…"}; a missing Igbo name falls back to English (I18N04).
 */
#[Fillable(['parent_id', 'type', 'slug', 'name', 'icon', 'sort', 'is_active'])]
class Category extends Model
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
            'type' => CategoryType::class,
            'name' => 'array',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => TaxonomySnapshot::forget());
        static::deleted(fn () => TaxonomySnapshot::forget());
    }

    /**
     * The name in the given language, falling back to English, never blank.
     */
    public function label(?string $locale = null): string
    {
        $names = $this->name ?? [];
        $locale ??= app()->getLocale();

        return ($names[$locale] ?? null) ?: ($names['en'] ?? $this->slug);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /**
     * @return HasMany<Category, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }
}
