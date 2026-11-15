<?php

namespace App\Modules\Requests\Models;

use App\Modules\Catalogue\Enums\ProfileKind;
use App\Modules\Catalogue\Enums\ProfileStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Concerns\InteractsWithMedia;
use App\Modules\Media\Contracts\HasPublicMedia;
use App\Modules\Media\Models\Upload;
use App\Modules\Orders\Models\Order;
use App\Modules\Requests\Enums\PreferredTime;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's service request addressed to one provider (REQ01–REQ03, JRN02).
 *
 * Photos are attached through the `photos` media collection, but stay private on
 * `media_private`: only the customer, the provider and staff can see them.
 *
 * @property-read Collection<int, Upload> $photos
 * @property-read Collection<int, Upload> $media
 */
class ServiceRequest extends Model implements HasPublicMedia
{
    use HasUlids, InteractsWithMedia;

    /** Nothing is mass-assigned: CreateServiceRequest sets every field explicitly. */
    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'submitted',
        'currency' => 'NGN',
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'status' => RequestStatus::class,
            'preferred_date' => 'date',
            'preferred_time' => PreferredTime::class,
            'budget_min_kobo' => 'integer',
            'budget_max_kobo' => 'integer',
            'agreed_amount_kobo' => 'integer',
            'quote_accepted_at' => 'datetime',
            'moderation_flags' => 'array',
            'version' => 'integer',
            'client_created_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'accepted_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id');
    }

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Profile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    /**
     * The provider's profiles, for showing their provider display name when `profile_id` wasn't set.
     *
     * @return HasMany<Profile, $this>
     */
    public function providerProfiles(): HasMany
    {
        return $this->hasMany(Profile::class, 'user_id', 'provider_id');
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
     * @return BelongsTo<Admin, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by');
    }

    /**
     * @return HasMany<Quote, $this>
     */
    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class)->orderBy('version');
    }

    /**
     * @return BelongsTo<Quote, $this>
     */
    public function acceptedQuote(): BelongsTo
    {
        return $this->belongsTo(Quote::class, 'accepted_quote_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * @return HasMany<ServiceRequestEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ServiceRequestEvent::class)->orderBy('id');
    }

    /**
     * Requests this user may see: everything they requested, and everything addressed
     * to them once it has passed moderation (held and rejected requests stay private to
     * the customer).
     *
     * @param  Builder<ServiceRequest>  $query
     */
    public function scopeFor(Builder $query, User $user): void
    {
        $id = $user->getKey();
        $query->where(fn (Builder $q) => $q->where('customer_id', $id)
            ->orWhere(fn (Builder $p) => $p->where('provider_id', $id)
                ->whereNotIn('status', [RequestStatus::Held, RequestStatus::Rejected])));
    }

    /** @return 'customer'|'provider'|null */
    public function roleOf(User $user): ?string
    {
        return match ($user->getKey()) {
            $this->customer_id => 'customer',
            $this->provider_id => 'provider',
            default => null,
        };
    }

    /** The provider's public name: their provider page's display name when published, otherwise first name + initial. */
    public function providerDisplayName(): string
    {
        if ($this->relationLoaded('profile') && $this->profile !== null && $this->profile->status === ProfileStatus::Published) {
            return $this->profile->display_name;
        }

        if ($this->relationLoaded('providerProfiles')) {
            $published = $this->providerProfiles->first(
                fn (Profile $p) => $p->kind === ProfileKind::Provider && $p->status === ProfileStatus::Published,
            );
            if ($published !== null) {
                return $published->display_name;
            }
        }

        return $this->provider->publicName();
    }

    public function mediaOwnerId(): string
    {
        return $this->customer_id;
    }

    /** Request photos are private between the customer and the provider, never copied to the public disk. */
    public function mediaIsPublic(): bool
    {
        return false;
    }

    /**
     * Sets a new status and logs it. The caller holds the row lock, bumps `version` and saves.
     *
     * @param  'customer'|'provider'|'admin'|'system'  $actorType
     * @param  array<string, mixed>  $data
     */
    public function transition(RequestStatus $to, string $actorType, ?string $actorId = null, ?string $reason = null, array $data = []): void
    {
        $from = $this->status;
        $this->status = $to;

        $this->logEvent($from?->value, $to->value, $actorType, $actorId, $reason, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function logEvent(?string $from, string $to, string $actorType, ?string $actorId = null, ?string $reason = null, array $data = []): void
    {
        $this->events()->create([
            'from_state' => $from,
            'to_state' => $to,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'reason' => $reason,
            'data' => $data ?: null,
            'created_at' => now(),
        ]);
    }
}
