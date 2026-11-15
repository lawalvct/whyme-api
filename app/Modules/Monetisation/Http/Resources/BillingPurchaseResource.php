<?php

namespace App\Modules\Monetisation\Http\Resources;

use App\Modules\Monetisation\Models\BillingPurchase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BillingPurchase
 */
class BillingPurchaseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'sku' => $this->sku->value,
            'kind' => $this->kind,
            'title' => $this->title,
            'amount_kobo' => $this->amount_kobo,
            'currency' => $this->currency,
            'term_days' => $this->term_days,
            'target_type' => $this->target_type,
            'target_id' => $this->target_id,
            'status' => $this->status,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'snapshot' => $this->snapshot ?? [],
            'payment_state' => $this->latestPayment?->state?->value,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
