<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Enums\ProfileStatus;
use App\Modules\Catalogue\Models\Concerns\HasSlug;
use App\Modules\Catalogue\Observers\ListingObserver;
use App\Modules\Identity\Enums\VerificationState;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Media\Concerns\InteractsWithMedia;
use App\Modules\Media\Contracts\HasPublicMedia;
use App\Modules\Media\Models\Upload;
use App\Modules\Platform\Support\SearchText;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A product or service listing (LST05). Contact details never live here: buyers
 * reach sellers only through WHY ME (COM01, SAF01). Photos are the `photos`
 * media collection, changed through the Gallery service.
 *
 * @property-read Collection<int, Upload> $photos
 * @property-read Collection<int, Upload> $media
 */
#[Fillable([
    'client_id', 'seller_id', 'kind', 'category_id', 'location_id', 'title', 'description',
    'price_kobo', 'currency', 'quantity', 'fulfilment', 'service_area_ids', 'availability_note',
])]
#[ObservedBy(ListingObserver::class)]
class Listing extends Model implements HasPublicMedia
{
    use HasSlug, HasUlids, InteractsWithMedia, SoftDeletes;

    protected function slugSource(): string
    {
        return 'title';
    }

    protected static function slugType(): string
    {
        return 'listing';
    }

    protected static function slugFallback(): string
    {
        return 'item';
    }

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
            'featured_until' => 'datetime',
            'expires_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function isFeatured(): bool
    {
        return $this->status === ListingStatus::Published
            && ! $this->trashed()
            && $this->featured_until !== null
            && $this->featured_until->isFuture();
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
     * The seller's profiles (business and/or provider). Use sellerProfile().
     *
     * @return HasMany<Profile, $this>
     */
    public function sellerProfiles(): HasMany
    {
        return $this->hasMany(Profile::class, 'user_id', 'seller_id');
    }

    /**
     * The seller's return and refund policy for this listing (shown to buyers once approved).
     *
     * @return HasOne<RefundPolicy, $this>
     */
    public function refundPolicy(): HasOne
    {
        return $this->hasOne(RefundPolicy::class);
    }

    /**
     * The approved policy's terms, or null (standard WHY ME protection only).
     *
     * @return array{accepts_returns: bool, return_days: int|null, conditions: string|null}|null
     */
    public function approvedRefundTerms(): ?array
    {
        $policy = $this->refundPolicy;

        return $policy !== null && $policy->isApproved() ? $policy->terms() : null;
    }

    /**
     * The seller's published profile for this kind of listing: their business
     * for a product, their provider page for a service.
     */
    public function sellerProfile(): ?Profile
    {
        return $this->sellerProfiles->first(
            fn (Profile $p) => $p->kind->listingKind() === $this->kind && $p->status === ProfileStatus::Published,
        );
    }

    /**
     * Admin-verified documents for this kind of selling (TRU01).
     */
    public function sellerIsVerified(): bool
    {
        $capability = $this->kind->requiredCapability();

        return $this->seller?->capabilities->contains(
            fn (UserCapability $c) => $c->capability === $capability && $c->verification_state === VerificationState::Verified,
        ) ?? false;
    }

    public function mediaOwnerId(): string
    {
        return $this->seller_id;
    }

    public function mediaIsPublic(): bool
    {
        return $this->status === ListingStatus::Published && ! $this->trashed();
    }

    /**
     * @param  Builder<Listing>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', ListingStatus::Published);
    }

    /**
     * @param  Builder<Listing>  $query
     */
    public function scopeFeatured(Builder $query): void
    {
        $query->where('status', ListingStatus::Published)
            ->whereNotNull('featured_until')
            ->where('featured_until', '>', now());
    }

    /**
     * The browse and search filters (UX05), from ListingFiltersRequest::filters().
     *
     * @param  Builder<Listing>  $query
     * @param  array{kind?: string|null, category_id?: int|null, location_ids?: list<int>|null, min_price?: int|null, max_price?: int|null, featured?: bool|null}  $filters
     */
    public function scopeMatching(Builder $query, array $filters): void
    {
        $query
            ->when($filters['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($filters['category_id'] ?? null, fn ($q, $v) => $q->where('category_id', $v))
            ->when(($filters['location_ids'] ?? null) !== null, fn ($q) => $q->whereIn('location_id', $filters['location_ids']))
            ->when(($filters['min_price'] ?? null) !== null, fn ($q) => $q->where('price_kobo', '>=', $filters['min_price']))
            ->when(($filters['max_price'] ?? null) !== null, fn ($q) => $q->where('price_kobo', '<=', $filters['max_price']))
            ->when(($filters['featured'] ?? null) === true, fn ($q) => $q->whereNotNull('featured_until')->where('featured_until', '>', now()));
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
