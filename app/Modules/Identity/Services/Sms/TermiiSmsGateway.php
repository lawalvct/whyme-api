<?php

namespace App\Modules\Identity\Services\Sms;

use App\Modules\Identity\Services\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Termii Messaging API (POST {base}/api/sms/send, checked against
 * developers.termii.com/messaging-api in Nov 2026).
 *
 * - The base URL is per account: copy it from the Termii dashboard.
 * - `from` must be a sender ID Termii has approved for the account (GET /api/sender-id).
 * - The `dnd` channel reaches numbers on Do-Not-Disturb, which OTPs need. Termii
 *   support switches it on per account; `generic` is for promotions only and
 *   isn't delivered to DND numbers (or to MTN numbers from 8pm to 8am).
 *
 * The SMS text (which holds the code) is never logged.
 */
class TermiiSmsGateway implements SmsGateway
{
    /**
     * @param  array{base_url: string, api_key: ?string, sender_id: string, channel: string}  $config
     */
    public function __construct(private readonly array $config) {}

    public function send(string $toE164, string $message): void
    {
        $this->sendAndReturnId($toE164, $message);
    }

    /**
     * Sends and returns Termii's message ID, for support queries and delivery reports.
     *
     * @throws SmsDeliveryFailed
     */
    public function sendAndReturnId(string $toE164, string $message): string
    {
        try {
            $response = $this->client()
                // Retry only when the connection failed; a refusal won't change on retry.
                ->retry(2, 500, fn ($e) => $e instanceof ConnectionException, throw: false)
                ->post('/api/sms/send', [
                    'api_key' => $this->apiKey(),
                    'to' => ltrim($toE164, '+'),
                    'from' => $this->config['sender_id'],
                    'sms' => $message,
                    'type' => 'plain',
                    'channel' => $this->config['channel'],
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Termii unreachable', ['to' => PhoneNumber::mask($toE164), 'error' => $e->getMessage()]);
            throw new SmsDeliveryFailed('Termii could not be reached: '.$e->getMessage(), previous: $e);
        }

        if ($response->failed() || $response->json('code') !== 'ok') {
            $reason = $this->reason($response);
            Log::warning('Termii refused SMS', ['to' => PhoneNumber::mask($toE164), 'status' => $response->status(), 'reason' => $reason]);
            throw new SmsDeliveryFailed("Termii refused the SMS (HTTP {$response->status()}): {$reason}");
        }

        $id = (string) ($response->json('message_id_str') ?? $response->json('message_id') ?? '');
        Log::info('SMS sent', ['provider' => 'termii', 'to' => PhoneNumber::mask($toE164), 'message_id' => $id]);

        return $id;
    }

    /**
     * Account balance, for the setup check (GET /api/get-balance).
     *
     * @return array{balance: float, currency: string, user: string}
     */
    public function balance(): array
    {
        $response = $this->get('/api/get-balance');

        return [
            'balance' => (float) $response->json('balance'),
            'currency' => (string) $response->json('currency'),
            'user' => trim((string) $response->json('user')),
        ];
    }

    /**
     * Sender IDs on the account and their status (GET /api/sender-id).
     *
     * @return list<array{sender_id: string, status: string}>
     */
    public function senderIds(): array
    {
        /** @var list<array{sender_id: string, status: string}> $ids */
        $ids = [];
        foreach ((array) $this->get('/api/sender-id')->json('content') as $row) {
            $ids[] = ['sender_id' => (string) ($row['sender_id'] ?? ''), 'status' => (string) ($row['status'] ?? '')];
        }

        return $ids;
    }

    private function get(string $path): Response
    {
        try {
            $response = $this->client()->get($path, ['api_key' => $this->apiKey()]);
        } catch (ConnectionException $e) {
            throw new SmsDeliveryFailed('Termii could not be reached: '.$e->getMessage(), previous: $e);
        }
        if ($response->failed()) {
            throw new SmsDeliveryFailed("Termii answered HTTP {$response->status()}: {$this->reason($response)}");
        }

        return $response;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->config['base_url'], '/'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }

    private function apiKey(): string
    {
        if (empty($this->config['api_key'])) {
            throw new SmsDeliveryFailed('TERMII_API_KEY is not set.');
        }

        return $this->config['api_key'];
    }

    /** Termii's error text, e.g. "Insufficient balance" or an unapproved sender ID. */
    private function reason(Response $response): string
    {
        $message = $response->json('message');

        return Str::limit(is_string($message) ? $message : $response->body(), 200);
    }
}
