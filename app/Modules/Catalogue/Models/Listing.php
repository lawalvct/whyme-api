<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Observers\ListingObserver;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Upload;
use App\Modules\Platform\Support\SearchText;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A product or service listing (LST05). Contact details never live here: buyers
 * reach sellers only through WHY ME (COM01, SAF01).
 */
#[Fillable([
    'client_id', 'seller_id', 'kind', 'category_id', 'location_id', 'title', 'description',
    'price_kobo', 'currency', 'quantity', 'fulfilment', 'service_area_ids', 'availability_note',
])]
#[ObservedBy(ListingObserver::class)]
class Listing extends Model
{
    use HasUlids, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'currency' => 'NGN',
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'kind' => ListingKind::class,
            'status' => ListingStatus::class,
            'price_kobo' => 'integer',
            'quantity' => 'integer',
            'fulfilment' => 'array',
            'service_area_ids' => 'array',
            'moderation_flags' => 'array',
            'submitted_at' => 'datetime',
            'published_at' => 'datetime',
            'expires_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * The gallery, in display order. Change it through ListingPhotos, not directly.
     *
     * @return BelongsToMany<Upload, $this>
     */
    public function photos(): BelongsToMany
    {
        return $this->belongsToMany(Upload::class, 'listing_media')
            ->withPivot('position')
            ->withTimestamps()
            ->orderByPivot('position');
    }

    /**
     * @param  Builder<Listing>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', ListingStatus::Published);
    }

    /**
     * The browse and search filters (UX05), from ListingFiltersRequest::filters().
     *
     * @param  Builder<Listing>  $query
     * @param  array{kind?: string|null, category_id?: int|null, location_ids?: list<int>|null, min_price?: int|null, max_price?: int|null}  $filters
     */
    public function scopeMatching(Builder $query, array $filters): void
    {
        $query
            ->when($filters['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($filters['category_id'] ?? null, fn ($q, $v) => $q->where('category_id', $v))
            ->when(($filters['location_ids'] ?? null) !== null, fn ($q) => $q->whereIn('location_id', $filters['location_ids']))
            ->when(($filters['min_price'] ?? null) !== null, fn ($q) => $q->where('price_kobo', '>=', $filters['min_price']))
            ->when(($filters['max_price'] ?? null) !== null, fn ($q) => $q->where('price_kobo', '<=', $filters['max_price']));
    }

    /**
     * Rebuilds the text keyword search reads: title, description, the category in
     * every language and the area, so "plumber warri" finds a plumbing listing in
     * Warri that never says either word (docs/01 §10). Public fields only.
     */
    public function refreshSearchText(): void
    {
        $this->unsetRelation('category');
        $this->unsetRelation('location');
        $names = array_values(array_filter($this->category->name ?? []));

        $this->search_text = SearchText::from($this->title, $this->description, ...[...$names, $this->location?->name]);
    }
}
