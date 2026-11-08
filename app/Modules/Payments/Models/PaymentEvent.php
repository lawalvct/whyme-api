<?php

namespace App\Modules\Payments\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Immutable history of a payment intent's states (PAY05: never overwrite as if it never happened).
 */
#[Fillable(['payment_intent_id', 'from_state', 'to_state', 'source', 'data', 'created_at'])]
class PaymentEvent extends Model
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
