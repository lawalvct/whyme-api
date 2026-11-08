<?php

namespace App\Modules\Orders\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One state change on an order: who, from what, to what, why (PRD §5, ORD06). Append-only.
 */
#[Fillable(['order_id', 'domain', 'from_state', 'to_state', 'actor_type', 'actor_id', 'reason', 'data', 'created_at'])]
class OrderEvent extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
