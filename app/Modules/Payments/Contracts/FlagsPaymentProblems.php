<?php

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Models\PaymentIntent;

/**
 * A payable that can show staff a payment problem (G06): the gateway still had no final
 * answer when the automatic checks stopped, or its answer needs finance. Optional: a
 * payment handler implements it when its thing (the order) has a staff queue.
 */
interface FlagsPaymentProblems
{
    /**
     * @param  'payment_unresolved'|'payment_mismatch'|'payment_reversed'  $reason
     */
    public function paymentNeedsStaff(PaymentIntent $intent, string $reason): void;

    /** The payment reached a final answer: a "still unresolved" flag raised for it can go. */
    public function paymentSettled(PaymentIntent $intent): void;
}
