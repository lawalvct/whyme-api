<?php

namespace App\Modules\Disputes\Http\Resources;

use App\Modules\Disputes\Models\Dispute;
use App\Modules\Disputes\Models\DisputeStatement;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A dispute as the buyer or the seller sees it: what was reported, where it stands,
 * every statement (staff appear as "WHY ME", never by name), and the outcome with its reason.
 *
 * @mixin Dispute
 */
class DisputeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $role = $this->order->roleOf($viewer);
        $active = $this->state->isActive();

        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            /** @var 'buyer'|'seller' */
            'role' => $role,
            'state' => $this->state->value,
            'category' => $this->category->value,
            'description' => $this->description,
            'amount_kobo' => $this->amount_kobo,
            'evidence_due_at' => $this->evidence_due_at?->toIso8601String(),
            'outcome' => $this->outcome?->value,
            'refund_kobo' => $this->refund_kobo,
            'resolution_note' => $this->resolution_note,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'opened_at' => $this->created_at?->toIso8601String(),
            'can_add_statement' => $active,
            'can_withdraw' => $active && $role === 'buyer',
            'statements' => $this->statements->map(fn (DisputeStatement $s) => [
                /** @var 'buyer'|'seller'|'admin' */
                'author' => $s->author_type,
                'mine' => $s->author_type === $role,
                'body' => $s->body,
                'at' => $s->created_at?->toIso8601String(),
            ])->values()->all(),
            'version' => $this->version,
        ];
    }
}
