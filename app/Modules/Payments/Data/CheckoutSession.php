<?php

namespace App\Modules\Payments\Data;

/**
 * The gateway's hosted checkout page for one payment intent.
 */
final readonly class CheckoutSession
{
    public function __construct(
        public string $url,
        public string $reference,
        public ?string $accessCode = null,
    ) {}
}
