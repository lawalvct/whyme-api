<?php

namespace App\Modules\Disputes\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One state change on a dispute: who, from what, to what, why. Append-only.
 */
#[Fillable(['dispute_id', 'from_state', 'to_state', 'actor_type', 'actor_id', 'reason', 'data', 'created_at'])]
class DisputeEvent extends Model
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
