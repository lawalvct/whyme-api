<?php

namespace App\Modules\Payments\Data;

use App\Modules\Payments\Enums\CollectionStatus;
use Carbon\CarbonImmutable;

/**
 * The gateway's answer about one transaction, from its verify API.
 */
final readonly class CollectionResult
{
    public function __construct(
        public CollectionStatus $status,
        public string $reference,
        public ?int $amountKobo = null,
        public ?string $currency = null,
        public ?int $feesKobo = null,
        public ?string $channel = null,
        public ?string $transactionId = null,
        public ?string $gatewayResponse = null,
        public ?CarbonImmutable $paidAt = null,
    ) {}

    /**
     * What is kept on the payment event: no card or customer details.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return array_filter([
            'status' => $this->status->value,
            'amount_kobo' => $this->amountKobo,
            'currency' => $this->currency,
            'fees_kobo' => $this->feesKobo,
            'channel' => $this->channel,
            'transaction_id' => $this->transactionId,
            'gateway_response' => $this->gatewayResponse,
        ], fn ($v) => $v !== null);
    }
}
