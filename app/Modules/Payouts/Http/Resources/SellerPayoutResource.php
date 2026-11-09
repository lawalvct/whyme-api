<?php

namespace App\Modules\Payouts\Http\Resources;

use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payout as the seller sees it: which order, how much, where to, and where it stands.
 * Internal reasons and staff names stay out.
 *
 * @mixin Payout
 */
class SellerPayoutResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = $this->account_snapshot ?? [];

        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'order_number' => $this->order->number,
            'amount_kobo' => $this->amount_kobo,
            /** Shown to the seller as: asked for (requested), on its way (pending_approval, queued, processing, needs_funding, reconciliation_required), paid, or being retried (failed, reversed). */
            'state' => $this->state->value,
            'paid' => $this->state === PayoutState::Succeeded,
            'bank_name' => (string) ($account['bank_name'] ?? ''),
            'account_last4' => (string) ($account['account_last4'] ?? ''),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }
}
