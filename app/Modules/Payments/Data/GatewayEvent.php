<?php

namespace App\Modules\Payments\Data;

/**
 * A webhook whose signature checked out. Its contents are still only a hint:
 * the payment is re-verified through the gateway's API before anything changes.
 */
final readonly class GatewayEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $key,
        public string $type,
        public ?string $reference,
        public array $payload,
        /** For refund events: the payment the refund belongs to. */
        public ?string $transactionReference = null,
    ) {}

    public function isRefund(): bool
    {
        return str_starts_with($this->type, 'refund.');
    }

    /** A payment (collection) event, as opposed to transfers, refunds, subscriptions… */
    public function isCollection(): bool
    {
        return str_starts_with($this->type, 'charge.');
    }
}
