<?php

namespace App\Modules\Notifications;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Disputes\Models\DisputeEvent;
use App\Modules\Jobs\Models\ApplicationEvent;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Monetisation\Models\BillingPurchase;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Notifications\Console\SendRemindersCommand;
use App\Modules\Notifications\Services\NotificationRules;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Payments\Models\RefundEvent;
use App\Modules\Payouts\Models\PayoutEvent;
use App\Modules\Requests\Models\ServiceRequestEvent;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Notifications (NOT01, NOT02) listen to the other modules' own history and status changes.
 * They act only after the transaction commits (a rolled-back action never notifies), and a
 * failure here is reported, never allowed to break the action that caused it.
 */
class NotificationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SendRemindersCommand::class]);
        }

        $rules = fn (): NotificationRules => $this->app->make(NotificationRules::class);

        OrderEvent::created(fn (OrderEvent $e) => $this->afterCommit(fn () => $rules()->orderEvent($e)));
        ServiceRequestEvent::created(fn (ServiceRequestEvent $e) => $this->afterCommit(fn () => $rules()->requestEvent($e)));
        ApplicationEvent::created(fn (ApplicationEvent $e) => $this->afterCommit(fn () => $rules()->applicationEvent($e)));
        DisputeEvent::created(fn (DisputeEvent $e) => $this->afterCommit(fn () => $rules()->disputeEvent($e)));
        RefundEvent::created(fn (RefundEvent $e) => $this->afterCommit(fn () => $rules()->refundEvent($e)));
        PayoutEvent::created(fn (PayoutEvent $e) => $this->afterCommit(fn () => $rules()->payoutEvent($e)));

        // Status changes: the old status is read now, the notification goes after the commit.
        Listing::updated(function (Listing $listing) use ($rules) {
            if ($listing->wasChanged('status')) {
                $from = $this->statusValue($listing->getOriginal('status'));
                $this->afterCommit(fn () => $rules()->listingChanged($listing, $from));
            }
        });
        Vacancy::updated(function (Vacancy $vacancy) use ($rules) {
            if ($vacancy->wasChanged('status')) {
                $from = $this->statusValue($vacancy->getOriginal('status'));
                $this->afterCommit(fn () => $rules()->vacancyChanged($vacancy, $from));
            }
        });
        BillingPurchase::updated(function (BillingPurchase $purchase) use ($rules) {
            if ($purchase->wasChanged('status') && $purchase->status === BillingPurchase::STATUS_PAID) {
                $this->afterCommit(fn () => $rules()->purchasePaid($purchase));
            }
        });
        Subscription::updated(function (Subscription $subscription) use ($rules) {
            if ($subscription->wasChanged('status') && $subscription->status === Subscription::STATUS_EXPIRED) {
                $this->afterCommit(fn () => $rules()->subscriptionEnded($subscription));
            }
        });
    }

    private function afterCommit(Closure $notify): void
    {
        DB::afterCommit(function () use ($notify) {
            try {
                $notify();
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private function statusValue(mixed $status): ?string
    {
        return $status instanceof \BackedEnum ? (string) $status->value : ($status === null ? null : (string) $status);
    }
}
