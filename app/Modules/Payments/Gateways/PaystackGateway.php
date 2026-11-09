<?php

namespace App\Modules\Payments\Gateways;

use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Data\CheckoutSession;
use App\Modules\Payments\Data\CollectionResult;
use App\Modules\Payments\Data\GatewayEvent;
use App\Modules\Payments\Data\RefundResult;
use App\Modules\Payments\Enums\CollectionStatus;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Exceptions\GatewayRejected;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Exceptions\InvalidWebhook;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Paystack (https://paystack.com/docs/payments/). Amounts are in kobo, the
 * reference is our payment intent ID, and the secret key never leaves the server.
 */
class PaystackGateway implements PaymentGateway
{
    /** How far a signed webhook's timestamp may be from now, per Paystack's guidance. */
    private const SIGNATURE_TOLERANCE_SECONDS = 300;

    /**
     * @param  array{base_url: string, secret_key: ?string, webhook_secret: ?string, timeout_seconds?: int}  $config
     */
    public function __construct(private readonly array $config) {}

    public function name(): string
    {
        return 'paystack';
    }

    public function initializeCheckout(PaymentIntent $intent, string $email, string $callbackUrl): CheckoutSession
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post('/transaction/initialize', [
            'email' => $email,
            'amount' => (string) $intent->amount_kobo,
            'currency' => $intent->currency,
            'reference' => $intent->getKey(),
            'callback_url' => $callbackUrl,
            // Paystack takes metadata as stringified JSON. cancel_action is where its
            // "Cancel payment" link goes: back to the order, which then re-checks.
            'metadata' => json_encode([
                'payment_intent_id' => $intent->getKey(),
                'payable_type' => $intent->payable_type,
                'payable_id' => $intent->payable_id,
                'cancel_action' => $callbackUrl,
            ]),
        ]));

        $url = $response->json('data.authorization_url');
        if (! $response->successful() || $response->json('status') !== true || ! is_string($url)) {
            throw new GatewayUnavailable('Paystack initialize failed: HTTP '.$response->status().' '.$response->json('message'));
        }

        return new CheckoutSession(
            url: $url,
            reference: (string) $response->json('data.reference', $intent->getKey()),
            accessCode: $response->json('data.access_code'),
        );
    }

    public function verifyCollection(string $reference): CollectionResult
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get('/transaction/verify/'.rawurlencode($reference)));

        if ($response->status() === 404 || ($response->status() === 400 && str_contains(strtolower((string) $response->json('message')), 'not found'))) {
            return new CollectionResult(CollectionStatus::NotFound, $reference);
        }
        if (! $response->successful() || $response->json('status') !== true) {
            throw new GatewayUnavailable('Paystack verify failed: HTTP '.$response->status().' '.$response->json('message'));
        }

        /** @var array<string, mixed> $data */
        $data = $response->json('data', []);
        $status = match ($data['status'] ?? null) {
            'success' => CollectionStatus::Succeeded,
            'failed' => CollectionStatus::Failed,
            'abandoned' => CollectionStatus::Abandoned,
            'reversed' => CollectionStatus::Reversed,
            // ongoing, pending, processing, queued: the money may still arrive.
            default => CollectionStatus::Pending,
        };

        return new CollectionResult(
            status: $status,
            reference: (string) ($data['reference'] ?? $reference),
            amountKobo: isset($data['amount']) ? (int) $data['amount'] : null,
            currency: isset($data['currency']) ? (string) $data['currency'] : null,
            feesKobo: isset($data['fees']) ? (int) $data['fees'] : null,
            channel: isset($data['channel']) ? (string) $data['channel'] : null,
            transactionId: isset($data['id']) ? (string) $data['id'] : null,
            gatewayResponse: isset($data['gateway_response']) ? mb_substr((string) $data['gateway_response'], 0, 255) : null,
            paidAt: $this->time($data['paid_at'] ?? $data['paidAt'] ?? null),
        );
    }

    public function refund(PaymentIntent $intent, Refund $refund): RefundResult
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post('/refund', array_filter([
            'transaction' => $intent->getKey(),
            'amount' => $refund->amount_kobo,
            'currency' => $refund->currency,
            // Ours, so a retry after a timeout finds the same refund instead of making a second one.
            'reference' => $refund->getKey(),
            'customer_note' => $refund->customer_note,
            'merchant_note' => mb_substr($refund->reason, 0, 255),
        ], fn ($v) => $v !== null && $v !== '')));

        // "A refund with reference … already exists": not a failure, fetch it.
        if ($response->status() === 409) {
            return $this->findRefund($refund->getKey());
        }
        if ($response->status() >= 500) {
            throw new GatewayUnavailable('Paystack refund failed: HTTP '.$response->status().' '.$response->json('message'));
        }
        if (! $response->successful() || $response->json('status') !== true || ! is_array($response->json('data'))) {
            throw new GatewayRejected((string) ($response->json('message') ?? 'Paystack refused the refund (HTTP '.$response->status().')'));
        }

        return $this->refundResult($response->json('data'), $refund->getKey());
    }

    public function findRefund(string $reference): RefundResult
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get('/refund', ['reference' => $reference]));

        if ($response->status() === 404) {
            return new RefundResult(RefundStatus::NotFound, $reference);
        }
        if (! $response->successful() || $response->json('status') !== true) {
            throw new GatewayUnavailable('Paystack refund lookup failed: HTTP '.$response->status().' '.$response->json('message'));
        }

        $items = $response->json('data');
        $match = is_array($items) ? ($items[0] ?? null) : null;

        return is_array($match) ? $this->refundResult($match, $reference) : new RefundResult(RefundStatus::NotFound, $reference);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function refundResult(array $data, string $reference): RefundResult
    {
        $gatewayStatus = isset($data['status']) ? (string) $data['status'] : null;

        return new RefundResult(
            status: match ($gatewayStatus) {
                'processed' => RefundStatus::Processed,
                'failed' => RefundStatus::Failed,
                'needs-attention' => RefundStatus::NeedsAttention,
                'processing' => RefundStatus::Processing,
                default => RefundStatus::Pending,
            },
            reference: (string) ($data['reference'] ?? $reference),
            refundId: isset($data['id']) ? (string) $data['id'] : null,
            amountKobo: isset($data['amount']) ? (int) $data['amount'] : null,
            gatewayStatus: $gatewayStatus,
            expectedAt: $this->time($data['expected_at'] ?? null),
            refundedAt: $this->time($data['refunded_at'] ?? null),
        );
    }

    public function parseWebhook(Request $request): GatewayEvent
    {
        $raw = $request->getContent();
        if (! $this->signatureIsValid($request, $raw)) {
            throw new InvalidWebhook('Paystack webhook signature is missing or wrong.');
        }

        $payload = json_decode($raw, true);
        if (! is_array($payload) || ! is_string($payload['event'] ?? null)) {
            throw new InvalidWebhook('Paystack webhook body is not an event.');
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        if (str_starts_with($payload['event'], 'refund.')) {
            // Refund events carry the payment's reference and, when we sent one, ours for the refund.
            $refundReference = isset($data['refund_reference']) ? (string) $data['refund_reference'] : null;
            $transaction = isset($data['transaction_reference']) ? (string) $data['transaction_reference'] : null;

            return new GatewayEvent(
                key: mb_substr($payload['event'].':'.($data['id'] ?? $refundReference ?? hash('sha256', $raw)), 0, 150),
                type: mb_substr($payload['event'], 0, 60),
                reference: $refundReference !== null ? mb_substr($refundReference, 0, 64) : null,
                payload: $payload,
                transactionReference: $transaction !== null ? mb_substr($transaction, 0, 64) : null,
            );
        }

        $id = $data['id'] ?? $data['reference'] ?? hash('sha256', $raw);

        return new GatewayEvent(
            key: mb_substr($payload['event'].':'.$id, 0, 150),
            type: mb_substr($payload['event'], 0, 60),
            reference: isset($data['reference']) ? mb_substr((string) $data['reference'], 0, 64) : null,
            payload: $payload,
        );
    }

    /**
     * Paystack signs webhooks two ways:
     * - `Paystack-Signature: t=<unix time>,v1=<sig>[,v1=…]`: HMAC-SHA512 of "<t>.<raw body>" with
     *   the whsec_ webhook secret. Old timestamps are refused so a captured webhook can't be replayed.
     * - the older `x-paystack-signature`: HMAC-SHA512 of the raw body with the secret key.
     */
    private function signatureIsValid(Request $request, string $raw): bool
    {
        $webhookSecret = $this->config['webhook_secret'] ?? null;
        $header = $request->header('Paystack-Signature');
        if (is_string($header) && is_string($webhookSecret) && $webhookSecret !== '' && $this->signedHeaderIsValid($header, $raw, $webhookSecret)) {
            return true;
        }

        $legacy = $request->header('x-paystack-signature');
        $secret = $this->config['secret_key'] ?? null;

        return is_string($legacy) && is_string($secret) && $secret !== ''
            && hash_equals(hash_hmac('sha512', $raw, $secret), strtolower(trim($legacy)));
    }

    private function signedHeaderIsValid(string $header, string $raw, string $secret): bool
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                // Some formats put the webhook ID in front: "whk_…:<hex>".
                $signatures[] = strtolower(str_contains($value, ':') ? substr($value, strrpos($value, ':') + 1) : $value);
            }
        }

        if ($timestamp === null || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::SIGNATURE_TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha512', $timestamp.'.'.$raw, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        $secret = $this->config['secret_key'] ?? null;
        if (! is_string($secret) || $secret === '') {
            throw new GatewayUnavailable('PAYSTACK_SECRET_KEY is not set.');
        }

        $http = Http::baseUrl(rtrim($this->config['base_url'], '/'))
            ->withToken($secret)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout($this->config['timeout_seconds'] ?? 15);

        try {
            return $call($http);
        } catch (ConnectionException $e) {
            throw new GatewayUnavailable('Paystack is unreachable: '.$e->getMessage(), previous: $e);
        }
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
