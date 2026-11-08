<?php

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Models\PaymentIntent;

/**
 * What a paid-for thing (an order, later a Pro plan) does once its payment is verified.
 * Runs inside the same database transaction that marks the intent succeeded (PAY06),
 * exactly once per intent.
 */
interface CollectsPayments
{
    public function collected(PaymentIntent $intent): void;
}
