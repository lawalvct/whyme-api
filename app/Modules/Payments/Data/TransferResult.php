<?php

namespace App\Modules\Payments\Data;

use App\Modules\Payments\Enums\TransferStatus;

/**
 * The gateway's answer about one transfer.
 */
final readonly class TransferResult
{
    public function __construct(
        public TransferStatus $status,
        public string $reference,
        public ?string $transferCode = null,
        public ?int $amountKobo = null,
        public ?int $feesKobo = null,
        public ?string $gatewayStatus = null,
        public ?string $message = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return array_filter([
            'status' => $this->status->value,
            'gateway_status' => $this->gatewayStatus,
            'transfer_code' => $this->transferCode,
            'amount_kobo' => $this->amountKobo,
            'fees_kobo' => $this->feesKobo,
            'message' => $this->message,
        ], fn ($v) => $v !== null);
    }
}
