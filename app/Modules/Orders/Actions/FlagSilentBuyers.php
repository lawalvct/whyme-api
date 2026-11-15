<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Puts orders whose buyer never answered into the staff queue (DEC07, STA03). The seller said
 * it was delivered, the deadline passed, and the buyer neither confirmed nor reported a problem.
 * This only flags: it releases nothing. A staff member decides, in ReleaseWithoutConfirmation
 * or by refunding. Each order is re-checked under its lock, so a buyer who confirms or opens a
 * dispute at the same moment is never flagged.
 */
class FlagSilentBuyers
{
    /** @return int how many orders were flagged */
    public function handle(int $limit = 200): int
    {
        $flagged = 0;
        $due = Order::query()
            ->where('fulfilment_state', FulfilmentState::CompletionSubmitted)
            ->where('funds_state', FundsState::Held)
            ->whereNull('attention')
            ->whereNotNull('confirm_due_at')
            ->where('confirm_due_at', '<=', now())
            ->orderBy('confirm_due_at')
            ->limit($limit)
            ->pluck('id');

        foreach ($due as $id) {
            $flagged += DB::transaction(function () use ($id): int {
                $order = Order::whereKey($id)->lockForUpdate()->first();
                if ($order === null
                    || $order->fulfilment_state !== FulfilmentState::CompletionSubmitted
                    || $order->funds_state !== FundsState::Held
                    || $order->attention !== null
                    || $order->confirm_due_at === null
                    || $order->confirm_due_at->isFuture()
                    || $order->hasActiveDispute()) {
                    return 0;
                }
                $order->attention = ChangeOrderState::BUYER_SILENT;
                $order->logEvent('attention', null, ChangeOrderState::BUYER_SILENT, 'system', data: ['confirm_due_at' => $order->confirm_due_at->toIso8601String()]);
                $order->save();

                return 1;
            });
        }

        return $flagged;
    }
}
