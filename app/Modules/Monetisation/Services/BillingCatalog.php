<?php

namespace App\Modules\Monetisation\Services;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Enums\ProfileKind;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Services\ListingCaps;
use App\Modules\Catalogue\Support\PhotoLimits;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Services\JobEntitlementService;
use App\Modules\Monetisation\Enums\BillingSku;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Platform\Services\Settings;

/**
 * Resolves current prices for digital features (Pro subscriptions, featured placements,
 * and job posts) and summarises a user's active plans, caps, and credits (MON01–MON06, PAY03, PAY09).
 */
class BillingCatalog
{
    public function __construct(
        private readonly Settings $settings,
        private readonly ListingCaps $caps,
        private readonly PhotoLimits $photos,
        private readonly JobEntitlementService $jobs,
    ) {}

    public function priceFor(BillingSku $sku): int
    {
        return (int) $this->settings->get($sku->settingKey(), $sku->defaultPriceKobo());
    }

    /**
     * @return list<array{sku: string, kind: 'subscription'|'featured_placement'|'job_post', title: string, description: string, price_kobo: int, currency: string, term_days: int, ios_store_sku: string}>
     */
    public function items(): array
    {
        $items = [];
        foreach (BillingSku::cases() as $sku) {
            $items[] = [
                'sku' => $sku->value,
                'kind' => $sku->kind(),
                'title' => $sku->title(),
                'description' => $sku->description(),
                'price_kobo' => $this->priceFor($sku),
                'currency' => 'NGN',
                'term_days' => $sku->termDays(),
                'ios_store_sku' => $sku->iosStoreSku(),
            ];
        }

        return $items;
    }

    /**
     * @return array{
     *   vendor_plan: array{tier: 'basic'|'pro', ends_at: string|null, cap: int, used: int, basic_cap: int, pro_cap: int, over_limit_count: int, max_listing_photos: int, max_profile_photos: int},
     *   provider_plan: array{tier: 'basic'|'pro', ends_at: string|null, cap: int, used: int, basic_cap: int, pro_cap: int, over_limit_count: int, max_listing_photos: int, max_profile_photos: int},
     *   jobs: array{free_job_available: bool, free_job_consumed_at: string|null, free_term_days: int, standard_credits_available: int, featured_credits_available: int}
     * }
     */
    public function summaryFor(User $user): array
    {
        return [
            'vendor_plan' => $this->planSummary($user, ListingKind::Product, ProfileKind::Business),
            'provider_plan' => $this->planSummary($user, ListingKind::Service, ProfileKind::Provider),
            'jobs' => $this->jobs->summaryFor($user),
        ];
    }

    /**
     * @return array{tier: 'basic'|'pro', ends_at: string|null, cap: int, used: int, basic_cap: int, pro_cap: int, over_limit_count: int, max_listing_photos: int, max_profile_photos: int}
     */
    private function planSummary(User $user, ListingKind $kind, ProfileKind $profileKind): array
    {
        $sub = $this->caps->activeSubscription($user, $kind);
        $isPro = $sub instanceof Subscription;
        $basicCap = $this->caps->basicLimit($kind);
        $proCap = $this->caps->proLimit($kind);
        $cap = $isPro ? $proCap : $basicCap;
        $used = $this->caps->used($user, $kind);

        $pausedByPlanExpiry = Listing::where('seller_id', $user->getKey())
            ->where('kind', $kind)
            ->where('status', ListingStatus::Paused)
            ->where('status_reason', 'plan_limit_paused')
            ->count();

        $overLimitCount = max(0, $used - $cap) + ($isPro ? 0 : $pausedByPlanExpiry);

        return [
            'tier' => $isPro ? 'pro' : 'basic',
            'ends_at' => $sub?->ends_at?->toIso8601String(),
            'cap' => $cap,
            'used' => $used,
            'basic_cap' => $basicCap,
            'pro_cap' => $proCap,
            'over_limit_count' => $overLimitCount,
            'max_listing_photos' => $this->photos->listing($user, $kind),
            'max_profile_photos' => $this->photos->profile($user, $profileKind),
        ];
    }
}
