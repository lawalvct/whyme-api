<?php

namespace App\Modules\Payouts\Http\Resources;

use App\Modules\Payouts\Models\PayoutAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The seller's payout account, masked: never the full account number (FIN04).
 *
 * @mixin PayoutAccount
 */
class PayoutAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'bank_code' => $this->bank_code,
            'bank_name' => $this->bank_name,
            'account_last4' => $this->account_last4,
            'account_name' => $this->account_name,
            'verified_at' => $this->verified_at?->toIso8601String(),
            /** Payouts wait until then after a change (cooling-off). Null when there's no wait. */
            'payouts_allowed_from' => $this->inCoolingOff() ? $this->payouts_allowed_from?->toIso8601String() : null,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
