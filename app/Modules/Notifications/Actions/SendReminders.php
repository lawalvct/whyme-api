<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Monetisation\Models\FeaturedPlacement;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Notifications\Enums\NotificationType;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;

/**
 * Reminders that come from time passing, not from an action (NOT01, DEC07): a buyer whose
 * confirmation deadline is within a day, a Pro plan ending within three days, a featured listing
 * ending within a day. Each is keyed by its deadline, so running it every hour reminds once.
 */
class SendReminders
{
    public function __construct(private readonly Notifier $notifier) {}

    /** @return int how many people were reminded */
    public function handle(): int
    {
        $sent = 0;

        $orders = Order::query()
            ->where('fulfilment_state', FulfilmentState::CompletionSubmitted)
            ->where('funds_state', FundsState::Held)
            ->whereNull('attention')
            ->whereBetween('confirm_due_at', [now(), now()->addDay()])
            ->limit(500)
            ->get();
        foreach ($orders as $order) {
            if ($order->hasActiveDispute()) {
                continue; // a reported problem is being handled: no "please confirm"
            }
            $sent += (int) ($this->notifier->notify(
                $order->buyer_id,
                NotificationType::OrderConfirmReminder,
                "order:{$order->getKey()}:confirm_reminder:{$order->confirm_due_at->timestamp}",
                ['number' => $order->number, 'title' => $order->title, 'date' => $order->confirm_due_at->copy()->timezone('Africa/Lagos')->format('j M Y')],
                "/orders/{$order->getKey()}",
            ) !== null);
        }

        $subscriptions = Subscription::active()->whereBetween('ends_at', [now(), now()->addDays(3)])->limit(500)->get();
        foreach ($subscriptions as $subscription) {
            $sent += (int) ($this->notifier->notify(
                $subscription->user_id,
                NotificationType::PlanEnding,
                "subscription:{$subscription->getKey()}:ending:{$subscription->ends_at->timestamp}",
                ['plan' => __("notifications.plans.{$subscription->plan}"), 'date' => $subscription->ends_at->copy()->timezone('Africa/Lagos')->format('j M Y')],
                '/sell/billing',
            ) !== null);
        }

        $placements = FeaturedPlacement::where('status', FeaturedPlacement::STATUS_ACTIVE)
            ->whereBetween('ends_at', [now(), now()->addDay()])
            ->limit(500)
            ->get();
        foreach ($placements as $placement) {
            $listing = Listing::find($placement->listing_id);
            $sent += (int) ($this->notifier->notify(
                $placement->user_id,
                NotificationType::FeaturedEnding,
                "featured:{$placement->getKey()}:ending:{$placement->ends_at->timestamp}",
                ['title' => $listing?->title ?? '', 'date' => $placement->ends_at->copy()->timezone('Africa/Lagos')->format('j M Y')],
                '/sell/billing',
            ) !== null);
        }

        return $sent;
    }
}
