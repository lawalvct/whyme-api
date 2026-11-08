<?php

namespace App\Modules\Messaging\Http\Controllers;

use App\Modules\Messaging\Actions\MarkConversationRead;
use App\Modules\Messaging\Actions\SendMessage;
use App\Modules\Messaging\Actions\StartConversation;
use App\Modules\Messaging\Http\Requests\SendMessageRequest;
use App\Modules\Messaging\Http\Requests\StartConversationRequest;
use App\Modules\Messaging\Http\Resources\ConversationResource;
use App\Modules\Messaging\Http\Resources\MessageResource;
use App\Modules\Messaging\Services\Inbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Buyer–seller chat (COM*). Someone else's conversation is a 404, never a 403.
 * Live updates come from Pusher when it's configured; otherwise the apps ask
 * for new messages every few seconds while a conversation is open.
 */
class ConversationController
{
    /**
     * The inbox, newest first.
     */
    public function index(Request $request, Inbox $inbox): AnonymousResourceCollection
    {
        return ConversationResource::collection($inbox->query($request->user())->simplePaginate(20));
    }

    /**
     * Unread messages across all conversations, for the badge in the header.
     */
    public function unread(Request $request, Inbox $inbox): JsonResponse
    {
        return response()->json(['data' => ['count' => $inbox->unreadCount($request->user())]]);
    }

    /**
     * "Message seller": opens the conversation about a listing or page, or the one already open.
     */
    public function store(StartConversationRequest $request, StartConversation $action, Inbox $inbox): ConversationResource
    {
        $conversation = $action->handle($request->user(), $request->validated('subject_type'), $request->validated('subject_id'));

        return ConversationResource::make($inbox->find($request->user(), $conversation->getKey()));
    }

    public function show(Request $request, string $conversation, Inbox $inbox): ConversationResource
    {
        return ConversationResource::make($inbox->find($request->user(), $conversation));
    }

    /**
     * Messages newest first, 30 at a time. Pass `before` (a message ID) for older ones.
     */
    public function messages(Request $request, string $conversation, Inbox $inbox): JsonResponse
    {
        $request->validate(['before' => ['nullable', 'string', 'ulid']]);
        $found = $inbox->find($request->user(), $conversation);
        $messages = $inbox->messages($request->user(), $found, $request->query('before'));

        /** @var list<array<string, mixed>> $data */
        $data = MessageResource::collection($messages)->resolve($request);

        return response()->json([
            'data' => $data,
            'next_before' => $messages->count() === 30 ? $messages->last()?->getKey() : null,
        ]);
    }

    /**
     * Send a message. `data.status` is `sent`, or `held` when a moderator must look first.
     * Clear contact or payment details are refused (422 `content_blocked`).
     */
    public function send(SendMessageRequest $request, string $conversation, SendMessage $action, Inbox $inbox): JsonResponse
    {
        $found = $inbox->find($request->user(), $conversation);
        $message = $action->handle($request->user(), $found, (string) $request->validated('body'), $request->validated('client_id'));

        return MessageResource::make($message)->response()->setStatusCode(201);
    }

    /**
     * Everything delivered so far counts as read.
     */
    public function read(Request $request, string $conversation, MarkConversationRead $action, Inbox $inbox): Response
    {
        $action->handle($request->user(), $inbox->find($request->user(), $conversation));

        return response()->noContent();
    }
}
