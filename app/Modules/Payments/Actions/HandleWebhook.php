<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Data\GatewayEvent;
use App\Modules\Payments\Exceptions\InvalidWebhook;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\ProviderEvent;
use App\Modules\Payments\Services\Gateways;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;

/**
 * A gateway webhook (docs/01 §8.2, §8.4): signature checked, stored raw once, and then
 * the payment is re-verified through the gateway's API. The webhook body is only a hint
 * that something changed; it is never trusted on its own.
 */
class HandleWebhook
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly CheckCollection $check,
    ) {}

    /**
     * @return string What happened, for the stored event and logs.
     *
     * @throws InvalidWebhook
     */
    public function handle(string $gateway, Request $request): string
    {
        $event = $this->gateways->gateway($gateway)->parseWebhook($request);

        try {
            $stored = ProviderEvent::create([
                'gateway' => $gateway, 'event_key' => $event->key, 'type' => $event->type,
                'reference' => $event->reference, 'payload' => $event->payload, 'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Seen before. Gateways resend until they get a 200, so this is normal (AT28).
            $stored = ProviderEvent::where('gateway', $gateway)->where('event_key', $event->key)->firstOrFail();
            if ($stored->processed_at !== null) {
                return 'duplicate';
            }
        }

        $outcome = $this->process($gateway, $event);
        $stored->update(['outcome' => $outcome, 'processed_at' => now()]);

        return $outcome;
    }

    private function process(string $gateway, GatewayEvent $event): string
    {
        if (! $event->isCollection()) {
            return 'ignored';
        }

        $intent = $event->reference !== null
            ? PaymentIntent::where('gateway', $gateway)->whereKey($event->reference)->first()
            : null;
        if (! $intent) {
            return 'unknown_reference';
        }
        if (! $intent->state->isOpen()) {
            return 'already_'.$intent->state->value;
        }

        return 'checked_'.$this->check->handle($intent, 'webhook')->state->value;
    }
}
