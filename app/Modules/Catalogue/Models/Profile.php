<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Catalogue\Enums\ProfileKind;
use App\Modules\Catalogue\Enums\ProfileStatus;
use App\Modules\Catalogue\Models\Concerns\HasSlug;
use App\Modules\Catalogue\Observers\ProfileObserver;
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
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * A business or service provider's public page (LST03, LST04). Phone, bank and
 * other contact details stay in private identity and finance records: buyers
 * reach the owner through WHY ME chat and requests (SAF01). Images are the
 * `logo` and `photos` media collections, changed through the Gallery service.
 *
 * @property-read Collection<int, Upload> $photos
 * @property-read Collection<int, Upload> $logo
 * @property-read Collection<int, Upload> $media
 * @property array<string, list<array{open: string, close: string}>>|null $opening_hours
 */
#[Fillable([
    'user_id', 'kind', 'display_name', 'category_id', 'location_id', 'about', 'opening_hours',
    'service_area_ids', 'years_experience', 'rate_note', 'availability_note',
])]
#[ObservedBy(ProfileObserver::class)]
class Profile extends Model implements HasPublicMedia
{
    use HasSlug, HasUlids, InteractsWithMedia;

    protected function slugSource(): string
    {
        return 'display_name';
    }

    protected static function slugType(): string
    {
        return 'profile';
    }

    protected static function slugFallback(): string
    {
        return 'seller';
    }

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'kind' => ProfileKind::class,
            'status' => ProfileStatus::class,
            'opening_hours' => 'array',
            'service_area_ids' => 'array',
            'years_experience' => 'integer',
            'moderation_flags' => 'array',
            'submitted_at' => 'datetime',
            'published_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
     * The profile picture or business logo (at most one).
     *
     * @return MorphToMany<Upload, $this>
     */
    public function logo(): MorphToMany
    {
        return $this->media()->wherePivot('collection', 'logo');
    }

    /**
     * @param  Builder<Profile>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', ProfileStatus::Published);
    }

    public function mediaOwnerId(): string
    {
        return $this->user_id;
    }

    public function mediaIsPublic(): bool
    {
        return $this->status === ProfileStatus::Published;
    }

    /**
     * Admin-verified documents for this kind of seller (TRU01). Shown as a
     * badge; it says documents were checked, not that the seller is trustworthy.
     */
    public function isVerified(): bool
    {
        $capability = $this->kind->requiredCapability();

        return $this->user?->capabilities->contains(
            fn (UserCapability $c) => $c->capability === $capability && $c->verification_state === VerificationState::Verified,
        ) ?? false;
    }

    /**
     * Name, about text, category in every language and the area, for keyword
     * search (docs/01 §10). Public fields only.
     */
    public function refreshSearchText(): void
    {
        $this->unsetRelation('category');
        $this->unsetRelation('location');
        $names = array_values(array_filter($this->category->name ?? []));

        $this->search_text = SearchText::from($this->display_name, $this->about, ...[...$names, $this->location?->name]);
    }
}
