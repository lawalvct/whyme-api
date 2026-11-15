<?php

namespace App\Modules\Monetisation\Actions;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Services\ListingCaps;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\JobEntitlement;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Ledger\Actions\PostTransaction;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Media\Jobs\SyncPublicMedia;
use App\Modules\Monetisation\Enums\BillingSku;
use App\Modules\Monetisation\Models\BillingPurchase;
use App\Modules\Monetisation\Models\FeaturedPlacement;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Payments\Contracts\CollectsPayments;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Platform\Services\Audit;

/**
 * Applies a verified payment for a digital feature purchase (MON01–MON05, PAY03, FIN02, AT43, AT45).
 *
 * Runs inside the same database transaction that marks the payment intent succeeded.
 * Revenue goes to `subscription_revenue`, `featured_revenue`, or `job_post_revenue`
 * (never `customer_funds_held`, preserving AT48).
 */
class MarkPurchasePaid implements CollectsPayments
{
    public function __construct(
        private readonly PostTransaction $ledger,
        private readonly ListingCaps $caps,
    ) {}

    public function collected(PaymentIntent $intent): void
    {
        $purchase = BillingPurchase::whereKey($intent->payable_id)->lockForUpdate()->firstOrFail();
        $paid = (int) $intent->paid_amount_kobo;
        $fees = (int) $intent->fees_kobo;

        $this->ledger->handle(
            kind: 'billing_purchase',
            key: 'billing_purchase:'.$intent->getKey(),
            lines: [
                Accounts::gatewayBalance($intent->gateway) => $paid - $fees,
                Accounts::PROCESSING_FEES => $fees,
                $purchase->sku->revenueAccount() => -$paid,
            ],
            orderId: null,
            paymentIntentId: $intent->getKey(),
            memo: "Digital feature {$purchase->number} ({$purchase->sku->value}) paid through {$intent->gateway}",
            currency: $intent->currency,
        );

        if ($purchase->status === BillingPurchase::STATUS_PAID) {
            return;
        }

        $purchase->status = BillingPurchase::STATUS_PAID;
        $purchase->paid_at = $intent->succeeded_at ?? now();
        $purchase->version++;
        $purchase->save();

        match ($purchase->sku->kind()) {
            'subscription' => $this->provisionSubscription($purchase),
            'featured_placement' => $this->provisionFeaturedPlacement($purchase),
            'job_post' => $this->provisionJobPost($purchase),
        };

        Audit::record('billing_purchase.paid', $purchase, new: [
            'sku' => $purchase->sku->value,
            'amount_kobo' => $paid,
            'gateway' => $intent->gateway,
        ], actor: $purchase->user);
    }

    private function provisionSubscription(BillingPurchase $purchase): void
    {
        $plan = (string) $purchase->sku->subscriptionPlan();
        $now = now();

        $active = Subscription::where('user_id', $purchase->user_id)
            ->where('plan', $plan)
            ->where('status', Subscription::STATUS_ACTIVE)
            ->where('ends_at', '>', $now)
            ->orderByDesc('ends_at')
            ->lockForUpdate()
            ->first();

        if ($active !== null) {
            $active->ends_at = $active->ends_at->copy()->addDays($purchase->term_days);
            $active->term_days += $purchase->term_days;
            $active->billing_purchase_id = $purchase->getKey();
            $active->save();
            $subscription = $active;
        } else {
            $subscription = Subscription::create([
                'user_id' => $purchase->user_id,
                'plan' => $plan,
                'status' => Subscription::STATUS_ACTIVE,
                'billing_purchase_id' => $purchase->getKey(),
                'term_days' => $purchase->term_days,
                'starts_at' => $now,
                'ends_at' => $now->copy()->addDays($purchase->term_days),
            ]);
        }

        // Automatically resume any listings that were paused when an earlier Pro plan expired, up to the Pro cap.
        $listingKind = $plan === Subscription::PLAN_VENDOR_PRO ? ListingKind::Product : ListingKind::Service;
        $user = $purchase->user;
        if ($user !== null) {
            $proCap = $this->caps->proLimit($listingKind);
            $used = $this->caps->used($user, $listingKind);
            $available = max(0, $proCap - $used);

            if ($available > 0) {
                $paused = Listing::where('seller_id', $user->getKey())
                    ->where('kind', $listingKind)
                    ->where('status', ListingStatus::Paused)
                    ->where('status_reason', 'plan_limit_paused')
                    ->orderByDesc('updated_at')
                    ->limit($available)
                    ->lockForUpdate()
                    ->get();

                foreach ($paused as $listing) {
                    $listing->status = ListingStatus::Published;
                    $listing->status_reason = null;
                    $listing->published_at ??= $now;
                    $listing->version++;
                    $listing->save();
                    SyncPublicMedia::after($listing);
                }
            }
        }

        Audit::record('subscription.activated', $subscription, new: [
            'plan' => $plan,
            'ends_at' => $subscription->ends_at?->toIso8601String(),
        ], actor: $purchase->user);
    }

    private function provisionFeaturedPlacement(BillingPurchase $purchase): void
    {
        $listing = Listing::whereKey($purchase->target_id)->lockForUpdate()->first();
        if ($listing === null) {
            return;
        }

        $now = now();
        if ($listing->status === ListingStatus::Published) {
            $startsAt = ($listing->featured_until !== null && $listing->featured_until->isFuture())
                ? $listing->featured_until->copy()
                : $now->copy();
            $endsAt = $startsAt->copy()->addDays($purchase->term_days);

            $placement = FeaturedPlacement::create([
                'user_id' => $purchase->user_id,
                'listing_id' => $listing->getKey(),
                'billing_purchase_id' => $purchase->getKey(),
                'term_days' => $purchase->term_days,
                'status' => FeaturedPlacement::STATUS_ACTIVE,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ]);

            $listing->featured_until = $endsAt;
            $listing->saveQuietly();
        } else {
            // Listing is still in draft, pending_review, or paused: clock waits until approved/published (MON05, AT45).
            $placement = FeaturedPlacement::create([
                'user_id' => $purchase->user_id,
                'listing_id' => $listing->getKey(),
                'billing_purchase_id' => $purchase->getKey(),
                'term_days' => $purchase->term_days,
                'status' => FeaturedPlacement::STATUS_PENDING_APPROVAL,
                'starts_at' => null,
                'ends_at' => null,
            ]);
        }

        Audit::record('featured_placement.purchased', $placement, new: [
            'listing_id' => $listing->getKey(),
            'status' => $placement->status,
            'term_days' => $placement->term_days,
        ], actor: $purchase->user);
    }

    private function provisionJobPost(BillingPurchase $purchase): void
    {
        $kind = $purchase->sku === BillingSku::JobFeatured30d
            ? JobEntitlement::KIND_FEATURED
            : JobEntitlement::KIND_STANDARD;

        $vacancy = $purchase->target_id !== null
            ? Vacancy::where('employer_id', $purchase->user_id)->whereKey($purchase->target_id)->lockForUpdate()->first()
            : null;

        $now = now();

        if ($vacancy !== null && $vacancy->status === VacancyStatus::Published && $kind === JobEntitlement::KIND_FEATURED) {
            // Promoting an already-published vacancy to Featured (MON03, DEC10).
            $expiresAt = ($vacancy->expires_at !== null && $vacancy->expires_at->isFuture())
                ? $vacancy->expires_at->copy()
                : $now->copy()->addDays($purchase->term_days);

            $entitlement = JobEntitlement::create([
                'employer_id' => $purchase->user_id,
                'kind' => $kind,
                'vacancy_id' => $vacancy->getKey(),
                'billing_purchase_id' => $purchase->getKey(),
                'term_days' => $purchase->term_days,
                'consumed_at' => $now,
                'expires_at' => $expiresAt,
            ]);

            $vacancy->is_featured = true;
            $vacancy->featured_until = $expiresAt;
            $vacancy->expires_at = $expiresAt;
            $vacancy->version++;
            $vacancy->save();
        } else {
            $entitlement = JobEntitlement::create([
                'employer_id' => $purchase->user_id,
                'kind' => $kind,
                'vacancy_id' => null,
                'billing_purchase_id' => $purchase->getKey(),
                'term_days' => $purchase->term_days,
                'consumed_at' => null,
                'expires_at' => null,
            ]);

            if ($vacancy !== null && $kind === JobEntitlement::KIND_FEATURED) {
                $vacancy->is_featured = true;
                $vacancy->saveQuietly();
            }
        }

        Audit::record('job_entitlement.purchased', $entitlement, new: [
            'kind' => $kind,
            'term_days' => $purchase->term_days,
            'vacancy_id' => $entitlement->vacancy_id,
        ], actor: $purchase->user);
    }
}
