<?php

namespace App\Modules\Requests\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One status change on a service request: who, from what, to what, why (PRD §5, REQ02). Append-only.
 */
#[Fillable(['service_request_id', 'from_state', 'to_state', 'actor_type', 'actor_id', 'reason', 'data', 'created_at'])]
class ServiceRequestEvent extends Model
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
