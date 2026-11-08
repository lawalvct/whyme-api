<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Gateways\PaystackGateway;
use Illuminate\Support\Manager;

/**
 * Gateway drivers by name: `app(Gateways::class)->driver('paystack')` (docs/01 §8.2).
 * Flutterwave and Nomba get drivers here behind the same contract.
 *
 * @method PaymentGateway driver(?string $driver = null)
 */
class Gateways extends Manager
{
    /** Gateways a buyer can pay with today. */
    public const ENABLED = ['paystack'];

    public function getDefaultDriver(): string
    {
        return 'paystack';
    }

    public function gateway(?string $name = null): PaymentGateway
    {
        return $this->driver($name);
    }

    protected function createPaystackDriver(): PaymentGateway
    {
        return new PaystackGateway($this->config->get('whyme.payments.paystack'));
    }
}
