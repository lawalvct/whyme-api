<?php

namespace App\Modules\Payments\Data;

/**
 * A bank account as the bank knows it, from the gateway's account lookup (FIN04).
 */
final readonly class ResolvedAccount
{
    public function __construct(
        public string $accountNumber,
        public string $accountName,
        public string $bankCode,
    ) {}
}
