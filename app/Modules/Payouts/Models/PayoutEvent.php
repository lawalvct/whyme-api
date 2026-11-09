<?php

namespace App\Modules\Payouts\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Immutable history of a payout's states.
 */
#[Fillable(['payout_id', 'from_state', 'to_state', 'source', 'actor_id', 'data', 'created_at'])]
class PayoutEvent extends Model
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
