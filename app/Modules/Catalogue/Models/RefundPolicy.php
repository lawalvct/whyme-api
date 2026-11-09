<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Identity\Models\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a seller says about returns and refunds on one listing. Buyers see it only once
 * WHY ME staff approve it; until then (or if rejected) WHY ME's standard protection applies.
 * Changing it sends it back for review.
 */
class RefundPolicy extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $table = 'listing_refund_policies';

    /** Every field is set by SaveRefundPolicy and ReviewRefundPolicy. */
    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'state' => self::PENDING,
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'accepts_returns' => 'boolean',
            'return_days' => 'integer',
            'reviewed_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by');
    }

    public function isApproved(): bool
    {
        return $this->state === self::APPROVED;
    }

    /**
     * What buyers see and orders keep (ORD01).
     *
     * @return array{accepts_returns: bool, return_days: int|null, conditions: string|null}
     */
    public function terms(): array
    {
        return [
            'accepts_returns' => $this->accepts_returns,
            'return_days' => $this->accepts_returns ? $this->return_days : null,
            'conditions' => $this->conditions,
        ];
    }
}
