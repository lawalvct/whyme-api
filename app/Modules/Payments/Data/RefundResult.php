<?php

namespace App\Modules\Payments\Data;

use App\Modules\Payments\Enums\RefundStatus;
use Carbon\CarbonImmutable;

/**
 * The gateway's answer about one refund.
 */
final readonly class RefundResult
{
    public function __construct(
        public RefundStatus $status,
        public string $reference,
        public ?string $refundId = null,
        public ?int $amountKobo = null,
        public ?string $gatewayStatus = null,
        public ?CarbonImmutable $expectedAt = null,
        public ?CarbonImmutable $refundedAt = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return array_filter([
            'status' => $this->status->value,
            'gateway_status' => $this->gatewayStatus,
            'refund_id' => $this->refundId,
            'amount_kobo' => $this->amountKobo,
        ], fn ($v) => $v !== null);
    }
}
