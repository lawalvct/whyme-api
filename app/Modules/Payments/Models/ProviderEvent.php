<?php

namespace App\Modules\Payments\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A gateway webhook exactly as received, stored once under its event key (AT28).
 */
#[Fillable(['gateway', 'event_key', 'type', 'reference', 'payload', 'outcome', 'received_at', 'processed_at'])]
class ProviderEvent extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
