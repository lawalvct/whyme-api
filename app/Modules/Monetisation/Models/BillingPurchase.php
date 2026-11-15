<?php

namespace App\Modules\Monetisation\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Monetisation\Enums\BillingSku;
use App\Modules\Payments\Models\PaymentIntent;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A purchase of a digital feature (Pro plan, featured placement, or job post) on the
 * website Business Center (MON01–MON06, PAY03). Snapshots the price and terms at creation.
 */
#[Fillable([
    'number', 'user_id', 'sku', 'kind', 'title', 'amount_kobo', 'currency',
    'term_days', 'target_type', 'target_id', 'status', 'paid_at', 'snapshot',
    'client_id', 'version',
])]
class BillingPurchase extends Model
{
    use HasUlids;

    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'sku' => BillingSku::class,
            'amount_kobo' => 'integer',
            'term_days' => 'integer',
            'paid_at' => 'datetime',
            'snapshot' => 'array',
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
     * @return HasOne<PaymentIntent, $this>
     */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(PaymentIntent::class, 'payable_id')
            ->where('payable_type', 'billing_purchase')
            ->latestOfMany('id');
    }
}
