<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Http\Resources\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Settings;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What the buyer and seller do to an order after checkout (ORD06, ORD07, STA01, DSP01).
 *
 * Each action is one allowed move: the row is locked, the actor and the from-state are
 * checked, the version the person saw must still be current, and an event is logged
 * (PRD §5). Repeating an action that already happened changes nothing and returns the
 * order (STA01: confirming twice is harmless).
 *
 * The seller can never mark an order paid or confirmed, or move money: only the buyer's
 * confirmation makes the funds eligible for release, and release itself is a WHY ME
 * decision in the release queue (docs/01 §8.3).
 */
class ChangeOrderState
{
    /**
     * @var array<string, array{actor: 'buyer'|'seller', from: list<FulfilmentState>, to: FulfilmentState}>
     */
    private const RULES = [
        // Seller
        'accept' => ['actor' => 'seller', 'from' => [FulfilmentState::Paid], 'to' => FulfilmentState::Accepted],
        'decline' => ['actor' => 'seller', 'from' => [FulfilmentState::Paid], 'to' => FulfilmentState::Cancelled],
        // Sent (delivery) or ready for pickup.
        'dispatch' => ['actor' => 'seller', 'from' => [FulfilmentState::Accepted], 'to' => FulfilmentState::Dispatched],
        // Delivered or handed over: asks the buyer to confirm.
        'complete' => ['actor' => 'seller', 'from' => [FulfilmentState::Accepted, FulfilmentState::Dispatched], 'to' => FulfilmentState::CompletionSubmitted],
        // Buyer
        'confirm' => ['actor' => 'buyer', 'from' => [FulfilmentState::Dispatched, FulfilmentState::CompletionSubmitted], 'to' => FulfilmentState::Completed],
        // Only before paying. After payment, cancelling is a refund, which WHY ME handles.
        'cancel' => ['actor' => 'buyer', 'from' => [FulfilmentState::AwaitingPayment], 'to' => FulfilmentState::Cancelled],
    ];

    /** The flag staff see when the buyer's deadline passed in silence (see FlagSilentBuyers). */
    public const BUYER_SILENT = 'buyer_silent';

    public function __construct(private readonly ContentGuard $guard, private readonly Settings $settings) {}

    /**
     * @param  key-of<self::RULES>  $action
     */
    public function handle(User $actor, Order $order, string $action, int $version, ?string $note = null): Order
    {
        $rule = self::RULES[$action];
        $note = $note !== null ? (trim($note) ?: null) : null;
        if ($note !== null) {
            $scan = $this->guard->scan($note);
            if ($scan->isBlocked()) {
                throw new ApiException('content_blocked', 422, fields: ['note' => [__('errors.content_blocked')]], data: ['reasons' => $scan->reasons]);
            }
        }

        $changed = DB::transaction(function () use ($actor, $order, $action, $rule, $version, $note) {
            $fresh = Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->roleOf($actor) !== $rule['actor']) {
                throw new ApiException('forbidden', 403);
            }
            // Already done (a double tap, or a retry after a lost response): nothing to change.
            if ($fresh->fulfilment_state === $rule['to'] && $this->sameOutcome($fresh, $action)) {
                return null;
            }
            if ($fresh->version !== $version) {
                throw $this->conflict($fresh, 'conflict');
            }
            if (! in_array($fresh->fulfilment_state, $rule['from'], true)) {
                throw $this->conflict($fresh, 'invalid_transition');
            }
            // A reported problem is being handled: confirming would release money WHY ME is holding (DSP03).
            if ($action === 'confirm' && $fresh->hasActiveDispute()) {
                throw $this->conflict($fresh, 'dispute_open');
            }

            $fresh->transition($rule['to'], $rule['actor'], $actor->getKey(), $note, ['action' => $action]);
            $this->sideEffects($fresh, $action);
            $fresh->version++;
            $fresh->save();

            return $fresh;
        });

        if ($changed === null) {
            return $order->fresh();
        }

        OrderUpdated::dispatch($changed);

        return $changed;
    }

    private function sideEffects(Order $order, string $action): void
    {
        switch ($action) {
            case 'complete':
                // The buyer's clock starts when the seller says it was delivered or handed over.
                $order->confirm_due_at = now()->addDays(max(1, (int) $this->settings->get('orders.confirm_window_days', 3)));
                break;

            case 'confirm':
                // A late "I got it" settles a silent-buyer flag: the buyer has now answered.
                if ($order->attention === self::BUYER_SILENT) {
                    $order->attention = null;
                    $order->logEvent('attention', self::BUYER_SILENT, 'cleared', 'buyer', $order->buyer_id);
                }
                $order->confirm_due_at = null;
                // Eligible for WHY ME's release queue, unless staff must look at the order first
                // (a duplicate payment, stock that ran out…): then the money stays held (STA02).
                if ($order->funds_state === FundsState::Held && $order->attention === null) {
                    $order->transition(FundsState::ReleaseEligible, 'buyer', $order->buyer_id);
                }
                break;

            case 'decline':
                // Paid but declined: the money can never go to the seller. It stays held until
                // WHY ME refunds the buyer (ORD08, DSP05); a cancellation is not a refund (ORD07).
                $order->cancelled_at = now();
                $order->attention = 'refund_due';
                $order->logEvent('attention', null, 'refund_due', 'system');
                break;

            case 'cancel':
                $order->cancelled_at = now();
                break;
        }
    }

    /** Cancelled by the buyer and declined by the seller both end "cancelled": only the same action repeats. */
    private function sameOutcome(Order $order, string $action): bool
    {
        return match ($action) {
            'decline' => $order->paid_at !== null,
            'cancel' => $order->paid_at === null,
            default => true,
        };
    }

    private function conflict(Order $fresh, string $code): ApiException
    {
        $fresh->load(['buyer', 'seller', 'deliveryLocation', 'latestPayment', 'latestDispute', 'refunds', 'latestPayout', 'events']);

        return new ApiException($code, 409, data: [
            'data' => OrderResource::make($fresh)->resolve(request() ?? Request::capture()),
        ]);
    }
}
