<?php

namespace App\Modules\Catalogue\Models\Concerns;

use App\Modules\Catalogue\Models\OldSlug;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * A readable, unique public address made from the record's name: /listings/infinix-hot-40i.
 * Two records with the same name get -2, -3… When the name changes the slug follows it, and
 * the old one is kept in `old_slugs` so shared links redirect instead of breaking.
 *
 * The model says which column the slug comes from (slugSource), its type in `old_slugs`
 * (slugType) and what to use when the name has no usable letters (slugFallback).
 *
 * @mixin Model
 */
trait HasSlug
{
    abstract protected function slugSource(): string;

    abstract protected static function slugType(): string;

    abstract protected static function slugFallback(): string;

    public static function bootHasSlug(): void
    {
        static::creating(function (Model $model) {
            /** @var Model&HasSlug $model */
            if (blank($model->getAttribute('slug'))) {
                $model->setAttribute('slug', $model->freshSlug());
            }
        });

        static::updating(function (Model $model) {
            /** @var Model&HasSlug $model */
            if ($model->isDirty($model->slugSource()) && ! $model->isDirty('slug')) {
                $model->setAttribute('slug', $model->freshSlug());
            }
        });

        static::updated(function (Model $model) {
            /** @var Model&HasSlug $model */
            if (! $model->wasChanged('slug')) {
                return;
            }
            $old = (string) $model->getOriginal('slug');
            if ($old !== '') {
                OldSlug::firstOrCreate(['type' => static::slugType(), 'slug' => $old], ['target_id' => $model->getKey()]);
            }
            // Renamed back to an earlier name: that slug is current again, not a redirect.
            OldSlug::where('type', static::slugType())->where('slug', $model->getAttribute('slug'))->delete();
        });
    }

    /**
     * The slug for the record's current name: the plain one if it's free, otherwise the next
     * number after the highest taken. Free means no other record uses it now or used it before.
     */
    public function freshSlug(): string
    {
        $name = (string) $this->getAttribute($this->slugSource());
        $base = trim(Str::limit(Str::slug($name), 80, ''), '-') ?: static::slugFallback();

        $used = static::query()->withoutGlobalScopes()
            ->where('slug', 'like', $base.'%')
            ->when($this->exists, fn (Builder $q) => $q->whereKeyNot($this->getKey()))
            ->pluck('slug')
            ->merge(OldSlug::where('type', static::slugType())
                ->where('slug', 'like', $base.'%')
                ->when($this->exists, fn ($q) => $q->where('target_id', '!=', $this->getKey()))
                ->pluck('slug'));

        if (! $used->contains($base)) {
            return $base;
        }

        $highest = $used->map(fn (string $slug) => preg_match('/^'.preg_quote($base, '/').'-(\d+)$/', $slug, $m) ? (int) $m[1] : 1)->max();

        return $base.'-'.($highest + 1);
    }

    /**
     * Finds a record by its slug, a slug it used before, or (for links made before slugs
     * existed) its ID, within the given query (e.g. published only). Callers compare the
     * record's slug with what was asked for and redirect when they differ.
     *
     * @param  Builder<static>  $query
     *
     * @throws ModelNotFoundException
     */
    public static function findForAddress(Builder $query, string $key): static
    {
        $found = (clone $query)->where('slug', $key)->first();
        if ($found === null && Str::isUlid($key)) {
            $found = (clone $query)->find(strtolower($key));
        }
        if ($found === null) {
            $target = OldSlug::where('type', static::slugType())->where('slug', $key)->value('target_id');
            $found = $target !== null ? (clone $query)->find($target) : null;
        }

        return $found ?? throw (new ModelNotFoundException)->setModel(static::class, [$key]);
    }
}
