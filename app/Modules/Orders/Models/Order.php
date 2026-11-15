<?php

namespace App\Modules\Orders\Models;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Models\LedgerEntry;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Requests\Models\Quote;
use App\Modules\Requests\Models\ServiceRequest;
use App\Modules\Taxonomy\Models\Location;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A protected order (ORD01): a snapshot of what was agreed, plus separate fulfilment
 * and funds states. Amounts are kobo and computed by the server, never sent by apps.
 * States change only through the Orders actions, which lock the row and log an event.
 *
 * @property array{listing_version?: int, description?: string, category?: array<string, string>, location?: string|null, seller_name?: string, thumb?: string|null, terms_version?: string, refund_policy?: array{accepts_returns: bool, return_days: int|null, conditions: string|null}|null} $snapshot
 * @property array{address?: string, note?: string|null}|null $delivery_details
 */
class Order extends Model
{
    use HasUlids;

    /** Nothing is mass-assigned: PlaceOrder sets every field explicitly. */
    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'fulfilment_state' => 'awaiting_payment',
        'funds_state' => 'awaiting_collection',
        'currency' => 'NGN',
        'delivery_fee_kobo' => 0,
        'buyer_fee_kobo' => 0,
        'commission_kobo' => 0,
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'kind' => ListingKind::class,
            'snapshot' => 'array',
            'delivery_details' => 'encrypted:array',
            'fulfilment_state' => FulfilmentState::class,
            'funds_state' => FundsState::class,
            'quantity' => 'integer',
            'unit_price_kobo' => 'integer',
            'subtotal_kobo' => 'integer',
            'delivery_fee_kobo' => 'integer',
            'buyer_fee_kobo' => 'integer',
            'total_kobo' => 'integer',
            'commission_kobo' => 'integer',
            'version' => 'integer',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'confirm_due_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class)->withTrashed();
    }

    /**
     * @return BelongsTo<ServiceRequest, $this>
     */
    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class, 'service_request_id');
    }

    /**
     * @return BelongsTo<Quote, $this>
     */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class, 'quote_id');
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function deliveryLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'delivery_location_id');
    }

    /**
     * @return HasMany<OrderEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class);
    }

    /**
     * The newest payment attempt (Payments module), for showing the buyer where it stands.
     *
     * @return HasOne<PaymentIntent, $this>
     */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(PaymentIntent::class, 'payable_id')->where('payable_type', 'order')->latestOfMany();
    }

    /**
     * Every payment attempt for this order, newest first (for staff).
     *
     * @return HasMany<PaymentIntent, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(PaymentIntent::class, 'payable_id')->where('payable_type', 'order')->latest('id');
    }

    /**
     * The newest "Report a problem" on this order (Disputes module), active or not.
     *
     * @return HasOne<Dispute, $this>
     */
    public function latestDispute(): HasOne
    {
        return $this->hasOne(Dispute::class)->latestOfMany();
    }

    /** A dispute is being handled: the money stays held and the buyer can't confirm (DSP03). */
    public function hasActiveDispute(): bool
    {
        return Dispute::where('active_order_id', $this->getKey())->exists();
    }

    /**
     * Refunds to the buyer (Payments module), newest first.
     *
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'payable_id')->where('payable_type', 'order')->latest('id');
    }

    /**
     * The newest payout of this order's money to the seller (Payouts module).
     *
     * @return HasOne<Payout, $this>
     */
    public function latestPayout(): HasOne
    {
        return $this->hasOne(Payout::class)->latestOfMany();
    }

    /**
     * The ledger lines posted for this order (for staff).
     *
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * Orders this user may see: everything they bought, and what was bought from them
     * once it is paid. An unpaid order is only the buyer's intention.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeFor(Builder $query, User $user): void
    {
        $id = $user->getKey();
        $query->where(fn (Builder $q) => $q->where('buyer_id', $id)
            ->orWhere(fn (Builder $s) => $s->where('seller_id', $id)->whereNotNull('paid_at')));
    }

    /** @return 'buyer'|'seller'|null */
    public function roleOf(User $user): ?string
    {
        return match ($user->getKey()) {
            $this->buyer_id => 'buyer',
            $this->seller_id => 'seller',
            default => null,
        };
    }

    /** What the seller is owed once the order is released: before any commission (none yet, DEC09). */
    public function sellerNetKobo(): int
    {
        return $this->subtotal_kobo + $this->delivery_fee_kobo - $this->commission_kobo;
    }

    /**
     * Sets a new state and logs it. The caller holds the row lock, bumps `version` and saves.
     *
     * @param  'buyer'|'seller'|'admin'|'system'  $actorType
     * @param  array<string, mixed>  $data
     */
    public function transition(FulfilmentState|FundsState $to, string $actorType, ?string $actorId = null, ?string $reason = null, array $data = []): void
    {
        $domain = $to instanceof FulfilmentState ? 'fulfilment' : 'funds';
        $column = $domain === 'fulfilment' ? 'fulfilment_state' : 'funds_state';
        $from = $this->{$column};
        $this->{$column} = $to;

        $this->logEvent($domain, $from?->value, $to->value, $actorType, $actorId, $reason, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function logEvent(string $domain, ?string $from, string $to, string $actorType, ?string $actorId = null, ?string $reason = null, array $data = []): void
    {
        $this->events()->create([
            'domain' => $domain, 'from_state' => $from, 'to_state' => $to,
            'actor_type' => $actorType, 'actor_id' => $actorId, 'reason' => $reason,
            'data' => $data ?: null, 'created_at' => now(),
        ]);
    }
}
