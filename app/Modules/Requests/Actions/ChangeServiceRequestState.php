<?php

namespace App\Modules\Requests\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Actions\ChangeOrderState;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Settings;
use App\Modules\Requests\Enums\QuoteStatus;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Events\ServiceRequestUpdated;
use App\Modules\Requests\Http\Resources\ServiceRequestResource;
use App\Modules\Requests\Models\ServiceRequest;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Customer and provider steps on a service request (REQ02, PRD §5).
 *
 * Each step locks the row, checks the actor, checks the version the person was
 * looking at, and logs an event. Repeating an action that already took place
 * changes nothing and returns the current request (STA01).
 *
 * Once work is `in_progress`, neither side can cancel in-app (plan default #1).
 */
class ChangeServiceRequestState
{
    /**
     * @var array<string, array{actor: 'customer'|'provider', from: list<RequestStatus>, to: RequestStatus}>
     */
    private const RULES = [
        // Provider
        'accept' => [
            'actor' => 'provider',
            'from' => [RequestStatus::Submitted],
            'to' => RequestStatus::Accepted,
        ],
        'decline' => [
            'actor' => 'provider',
            'from' => [RequestStatus::Submitted, RequestStatus::Accepted],
            'to' => RequestStatus::Declined,
        ],
        'start' => [
            'actor' => 'provider',
            'from' => [RequestStatus::Accepted],
            'to' => RequestStatus::InProgress,
        ],
        'complete' => [
            'actor' => 'provider',
            'from' => [RequestStatus::Accepted, RequestStatus::InProgress],
            'to' => RequestStatus::CompletionSubmitted,
        ],
        // Customer
        'confirm' => [
            'actor' => 'customer',
            'from' => [RequestStatus::InProgress, RequestStatus::CompletionSubmitted],
            'to' => RequestStatus::Completed,
        ],
        'cancel' => [
            'actor' => 'customer',
            'from' => [RequestStatus::Held, RequestStatus::Submitted, RequestStatus::Accepted],
            'to' => RequestStatus::Cancelled,
        ],
    ];

    public function __construct(
        private readonly ContentGuard $guard,
        private readonly Settings $settings,
    ) {}

    /**
     * @param  key-of<self::RULES>  $action
     */
    public function handle(User $actor, ServiceRequest $serviceRequest, string $action, int $version, ?string $note = null): ServiceRequest
    {
        $rule = self::RULES[$action];
        $note = $note !== null ? (trim($note) ?: null) : null;
        if ($note !== null) {
            $scan = $this->guard->scan($note);
            if ($scan->isBlocked()) {
                throw new ApiException('content_blocked', 422, fields: ['note' => [__('errors.content_blocked')]], data: ['reasons' => $scan->reasons]);
            }
        }

        $syncedOrder = null;

        $changed = DB::transaction(function () use ($actor, $serviceRequest, $action, $rule, $version, $note, &$syncedOrder) {
            $fresh = ServiceRequest::whereKey($serviceRequest->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->roleOf($actor) !== $rule['actor']) {
                throw new ApiException('forbidden', 403);
            }
            // Already done (a double tap, or a retry after a lost response): nothing to change.
            if ($fresh->status === $rule['to']) {
                return null;
            }
            if ($fresh->version !== $version) {
                throw $this->conflict($fresh, 'conflict');
            }
            if (! in_array($fresh->status, $rule['from'], true)) {
                throw $this->conflict($fresh, 'invalid_transition');
            }
            if (in_array($action, ['start', 'complete'], true) && $fresh->accepted_quote_id === null && $fresh->quotes()->exists()) {
                throw $this->conflict($fresh, 'quote_not_accepted');
            }

            $order = $fresh->order_id !== null
                ? Order::whereKey($fresh->order_id)->lockForUpdate()->first()
                : null;

            if ($order !== null) {
                if ($action === 'cancel' && $order->paid_at !== null) {
                    throw $this->conflict($fresh, 'invalid_transition');
                }
                if ($action === 'confirm' && $order->hasActiveDispute()) {
                    throw $this->conflict($fresh, 'dispute_open');
                }
            }

            $fresh->transition($rule['to'], $rule['actor'], $actor->getKey(), $note, ['action' => $action]);
            $this->sideEffects($fresh, $action);
            if ($order !== null) {
                $syncedOrder = $this->syncOrder($order, $action, $actor->getKey(), $note);
            }
            $fresh->version++;
            $fresh->save();

            return $fresh;
        });

        if ($changed === null) {
            return $serviceRequest->fresh();
        }

        if ($syncedOrder !== null) {
            OrderUpdated::dispatch($syncedOrder);
        }

        ServiceRequestUpdated::dispatch($changed);

        return $changed;
    }

    private function syncOrder(Order $order, string $action, string $actorId, ?string $note): ?Order
    {
        switch ($action) {
            case 'start':
                if ($order->paid_at !== null && in_array($order->fulfilment_state, [FulfilmentState::Paid, FulfilmentState::Accepted], true)) {
                    if ($order->fulfilment_state === FulfilmentState::Paid) {
                        $order->transition(FulfilmentState::Accepted, 'seller', $actorId, null, ['action' => 'accept']);
                    }
                    $order->transition(FulfilmentState::Dispatched, 'seller', $actorId, $note, ['action' => 'dispatch']);
                    $order->version++;
                    $order->save();

                    return $order;
                }
                break;

            case 'complete':
                if ($order->paid_at !== null && in_array($order->fulfilment_state, [FulfilmentState::Paid, FulfilmentState::Accepted, FulfilmentState::Dispatched], true)) {
                    if ($order->fulfilment_state === FulfilmentState::Paid) {
                        $order->transition(FulfilmentState::Accepted, 'seller', $actorId, null, ['action' => 'accept']);
                    }
                    $order->transition(FulfilmentState::CompletionSubmitted, 'seller', $actorId, $note, ['action' => 'complete']);
                    $order->confirm_due_at = now()->addDays(max(1, (int) $this->settings->get('orders.confirm_window_days', 3)));
                    $order->version++;
                    $order->save();

                    return $order;
                }
                break;

            case 'confirm':
                if ($order->paid_at !== null && in_array($order->fulfilment_state, [FulfilmentState::Paid, FulfilmentState::Accepted, FulfilmentState::Dispatched, FulfilmentState::CompletionSubmitted], true)) {
                    $order->transition(FulfilmentState::Completed, 'buyer', $actorId, $note, ['action' => 'confirm']);
                    if ($order->attention === ChangeOrderState::BUYER_SILENT) {
                        $order->attention = null;
                        $order->logEvent('attention', ChangeOrderState::BUYER_SILENT, 'cleared', 'buyer', $order->buyer_id);
                    }
                    $order->confirm_due_at = null;
                    if ($order->funds_state === FundsState::Held && $order->attention === null) {
                        $order->transition(FundsState::ReleaseEligible, 'buyer', $order->buyer_id);
                    }
                    $order->version++;
                    $order->save();

                    return $order;
                }
                break;

            case 'decline':
                if ($order->fulfilment_state !== FulfilmentState::Cancelled) {
                    $order->transition(FulfilmentState::Cancelled, 'seller', $actorId, $note, ['action' => 'decline']);
                    $order->cancelled_at = now();
                    if ($order->paid_at !== null) {
                        $order->attention = 'refund_due';
                        $order->logEvent('attention', null, 'refund_due', 'system');
                    }
                    $order->version++;
                    $order->save();

                    return $order;
                }
                break;

            case 'cancel':
                if ($order->paid_at === null && $order->fulfilment_state === FulfilmentState::AwaitingPayment) {
                    $order->transition(FulfilmentState::Cancelled, 'buyer', $actorId, $note, ['action' => 'cancel']);
                    $order->cancelled_at = now();
                    $order->version++;
                    $order->save();

                    return $order;
                }
                break;
        }

        return null;
    }

    private function sideEffects(ServiceRequest $serviceRequest, string $action): void
    {
        switch ($action) {
            case 'accept':
                $serviceRequest->accepted_at = now();
                break;
            case 'start':
                $serviceRequest->started_at ??= now();
                break;
            case 'complete':
                $serviceRequest->started_at ??= now();
                break;
            case 'confirm':
                $serviceRequest->completed_at = now();
                break;
            case 'decline':
            case 'cancel':
                $serviceRequest->cancelled_at = now();
                $serviceRequest->quotes()
                    ->where('status', QuoteStatus::Sent)
                    ->update([
                        'status' => QuoteStatus::Rejected->value,
                        'rejected_at' => now(),
                        'updated_at' => now(),
                    ]);
                break;
        }
    }

    private function conflict(ServiceRequest $fresh, string $code): ApiException
    {
        $fresh->load([...ServiceRequestResource::WITH, 'events']);

        return new ApiException($code, 409, data: [
            'data' => ServiceRequestResource::make($fresh)->resolve(request() ?? Request::capture()),
        ]);
    }
}
