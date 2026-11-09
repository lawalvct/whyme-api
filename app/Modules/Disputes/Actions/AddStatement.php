<?php

namespace App\Modules\Disputes\Actions;

use App\Modules\Disputes\Models\Dispute;
use App\Modules\Disputes\Models\DisputeStatement;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use App\Modules\Trust\Services\ContentGuard;

/**
 * The buyer's or seller's side of the story, or a message from WHY ME staff (DSP03).
 * Both sides see every statement. Contact and bank details are refused, as in chat;
 * staff can already read the conversation if they need it.
 */
class AddStatement
{
    public function __construct(private readonly ContentGuard $guard) {}

    public function handle(User|Admin $author, Dispute $dispute, string $body): DisputeStatement
    {
        if (! $dispute->state->isActive()) {
            throw new ApiException('dispute_closed', 409);
        }

        $body = trim($body);
        if ($author instanceof User) {
            $role = $dispute->order->roleOf($author) ?? throw new ApiException('forbidden', 403);
            $scan = $this->guard->scan($body);
            if ($scan->isBlocked()) {
                throw new ApiException('content_blocked', 422, fields: ['body' => [__('errors.content_blocked')]], data: ['reasons' => $scan->reasons]);
            }
        } else {
            $role = 'admin';
        }

        $statement = $dispute->statements()->create([
            'author_type' => $role,
            'author_id' => (string) $author->getAuthIdentifier(),
            'body' => $body,
            'created_at' => now(),
        ]);

        if ($author instanceof Admin) {
            Audit::record('dispute.statement', $dispute, new: ['body' => $body], actor: $author);
        }
        OrderUpdated::dispatch($dispute->order);

        return $statement;
    }
}
