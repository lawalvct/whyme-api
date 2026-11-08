<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Enums\MessageStatus;
use App\Modules\Messaging\Events\MessageDelivered;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Trust\Enums\ScanVerdict;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Sends a chat message (COM*, docs/01 §7). ContentGuard decides first:
 * clear contact or payment details are refused with a reason the sender can
 * fix (nothing is stored); uncertain ones are held for a moderator and only
 * the sender sees them; the rest reach the other side at once.
 *
 * `client_id` makes a resend after a lost answer return the same message.
 */
class SendMessage
{
    public function __construct(private readonly ContentGuard $guard) {}

    public function handle(User $sender, Conversation $conversation, string $body, ?string $clientId): Message
    {
        if ($clientId !== null && ($existing = $this->existing($sender, $clientId))) {
            return $existing;
        }

        if ($conversation->isClosed()) {
            throw new ApiException('conversation_closed', 409);
        }

        $scan = $this->guard->scan($body);
        if ($scan->isBlocked()) {
            throw new ApiException('content_blocked', 422, fields: ['body' => [__('errors.content_blocked')]], data: ['reasons' => $scan->reasons]);
        }
        $held = $scan->verdict === ScanVerdict::Hold;

        try {
            $message = DB::transaction(function () use ($sender, $conversation, $body, $clientId, $held, $scan) {
                $message = Message::create([
                    'conversation_id' => $conversation->getKey(),
                    'sender_id' => $sender->getKey(),
                    'client_id' => $clientId,
                    'body' => $body,
                    'status' => $held ? MessageStatus::Held : MessageStatus::Sent,
                    'moderation_reasons' => $scan->reasons ?: null,
                    'delivered_at' => $held ? null : now(),
                ]);

                $updates = [$conversation->readColumnFor($sender) => now()];
                if (! $held) {
                    $updates += ['last_message_id' => $message->getKey(), 'last_message_at' => $message->delivered_at];
                }
                Conversation::whereKey($conversation->getKey())->update($updates);

                return $message;
            });
        } catch (UniqueConstraintViolationException $e) {
            // The same message sent twice at once: return the one that won.
            return ($clientId !== null ? $this->existing($sender, $clientId) : null) ?? throw $e;
        }

        if (! $held) {
            MessageDelivered::dispatch($message, $conversation->otherPartyId($sender));
        }

        return $message;
    }

    private function existing(User $sender, string $clientId): ?Message
    {
        return Message::where('sender_id', $sender->getKey())->where('client_id', $clientId)->first();
    }
}
