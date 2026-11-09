<?php

namespace App\Modules\Payouts\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where a seller's payouts go (FIN04). The full number is encrypted and used only to
 * create the gateway's transfer recipient; everything else shows the last 4 digits.
 */
class PayoutAccount extends Model
{
    use HasUlids;

    /** Every field is set by SavePayoutAccount. */
    protected $guarded = ['*'];

    /** Never in arrays or JSON, even by accident. */
    protected $hidden = ['account_number', 'recipients'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'account_number' => 'encrypted',
            'recipients' => 'array',
            'verified_at' => 'datetime',
            'payouts_allowed_from' => 'datetime',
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

    /** Waiting out the cooling-off period after a change (DEC15). */
    public function inCoolingOff(): bool
    {
        return $this->payouts_allowed_from !== null && $this->payouts_allowed_from->isFuture();
    }

    /**
     * @return array{bank_name: string, account_last4: string, account_name: string}
     */
    public function snapshot(): array
    {
        return ['bank_name' => $this->bank_name, 'account_last4' => $this->account_last4, 'account_name' => $this->account_name];
    }
}
