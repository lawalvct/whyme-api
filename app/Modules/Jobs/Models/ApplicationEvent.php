<?php

namespace App\Modules\Jobs\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One status change on a job application: who, from what, to what, why (JOB03). Append-only.
 */
#[Fillable(['application_id', 'from_state', 'to_state', 'actor_type', 'actor_id', 'reason', 'data', 'created_at'])]
class ApplicationEvent extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
