<?php

namespace App\Modules\Monetisation\Actions;

use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Monetisation\Enums\BillingSku;
use App\Modules\Monetisation\Models\BillingPurchase;
use App\Modules\Monetisation\Services\BillingCatalog;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use App\Modules\Platform\Services\Features;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates a purchase for a digital feature (Pro plan, featured placement, or job post)
 * on the website Business Center (MON01–MON06, PAY03, PAY09, AT43, AT46).
 */
class CreateBillingPurchase
{
    public function __construct(
        private readonly BillingCatalog $catalog,
        private readonly Features $features,
    ) {}

    /**
     * @param  array{sku: string, listing_id?: string|null, vacancy_id?: string|null, expected_price_kobo?: int|null, platform?: string|null, client_id?: string|null}  $input
     */
    public function handle(User $user, array $input): BillingPurchase
    {
        $sku = BillingSku::from($input['sku']);
        $platform = strtolower((string) ($input['platform'] ?? 'web'));

        // Android never sells digital features inside the app; iOS uses Apple IAP only when enabled (PAY03, docs/01 §8.1).
        if ($platform === 'android') {
            throw new ApiException('billing_surface_not_allowed', 403);
        }
        if ($platform === 'ios' && ! $this->features->enabled('iap_ios_enabled')) {
            throw new ApiException('billing_surface_not_allowed', 403);
        }

        $clientId = $input['client_id'] ?? null;
        if ($clientId !== null && ($existing = BillingPurchase::where('user_id', $user->getKey())->where('client_id', $clientId)->first())) {
            return $existing;
        }

        $priceKobo = $this->catalog->priceFor($sku);
        if (isset($input['expected_price_kobo']) && (int) $input['expected_price_kobo'] !== $priceKobo) {
            // Block checkout when the client/store price and the server price disagree (MON06, PAY09, AT46).
            throw new ApiException('price_mismatch', 409, data: [
                'expected_price_kobo' => (int) $input['expected_price_kobo'],
                'current_price_kobo' => $priceKobo,
            ]);
        }

        $requiredCap = $sku->requiredCapability();
        if ($requiredCap !== null && ! $user->hasCapability($requiredCap)) {
            throw new ApiException('capability_required', 403, data: ['capability' => $requiredCap->value]);
        }

        $targetType = null;
        $targetId = null;
        $targetSnapshot = [];

        if ($sku->kind() === 'featured_placement') {
            $listingId = (string) ($input['listing_id'] ?? '');
            $listing = Listing::where('seller_id', $user->getKey())->find($listingId);
            if ($listing === null) {
                throw new ApiException('not_found', 404);
            }
            if (! $user->hasCapability($listing->kind->requiredCapability())) {
                throw new ApiException('capability_required', 403, data: ['capability' => $listing->kind->requiredCapability()->value]);
            }
            if (in_array($listing->status, [ListingStatus::Rejected, ListingStatus::Hidden, ListingStatus::Removed], true)) {
                throw new ApiException('invalid_transition', 409);
            }
            $targetType = 'listing';
            $targetId = $listing->getKey();
            $targetSnapshot = [
                'listing_id' => $listing->getKey(),
                'listing_title' => $listing->title,
                'listing_kind' => $listing->kind->value,
                'listing_status' => $listing->status->value,
            ];
        } elseif ($sku->kind() === 'job_post' && ! empty($input['vacancy_id'])) {
            $vacancy = Vacancy::where('employer_id', $user->getKey())->find((string) $input['vacancy_id']);
            if ($vacancy === null) {
                throw new ApiException('not_found', 404);
            }
            if (in_array($vacancy->status, [VacancyStatus::Closed, VacancyStatus::Rejected, VacancyStatus::Hidden], true)) {
                throw new ApiException('invalid_transition', 409);
            }
            $targetType = 'vacancy';
            $targetId = $vacancy->getKey();
            $targetSnapshot = [
                'vacancy_id' => $vacancy->getKey(),
                'vacancy_title' => $vacancy->title,
                'vacancy_status' => $vacancy->status->value,
            ];
        }

        try {
            $purchase = DB::transaction(function () use ($user, $sku, $priceKobo, $targetType, $targetId, $targetSnapshot, $clientId) {
                // Reuse an existing unpaid purchase for the exact same SKU, target and price when no client_id was supplied.
                if ($clientId === null) {
                    $reusable = BillingPurchase::where('user_id', $user->getKey())
                        ->where('sku', $sku)
                        ->where('target_type', $targetType)
                        ->where('target_id', $targetId)
                        ->where('amount_kobo', $priceKobo)
                        ->where('status', BillingPurchase::STATUS_AWAITING_PAYMENT)
                        ->latest('id')
                        ->lockForUpdate()
                        ->first();
                    if ($reusable !== null) {
                        return $reusable;
                    }
                }

                return BillingPurchase::create([
                    'number' => 'WMB-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                    'user_id' => $user->getKey(),
                    'sku' => $sku,
                    'kind' => $sku->kind(),
                    'title' => $sku->title(),
                    'amount_kobo' => $priceKobo,
                    'currency' => 'NGN',
                    'term_days' => $sku->termDays(),
                    'target_type' => $targetType,
                    'target_id' => $targetId,
                    'status' => BillingPurchase::STATUS_AWAITING_PAYMENT,
                    'snapshot' => [
                        'sku' => $sku->value,
                        'title' => $sku->title(),
                        'price_kobo' => $priceKobo,
                        'term_days' => $sku->termDays(),
                        ...$targetSnapshot,
                    ],
                    'client_id' => $clientId,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return BillingPurchase::where('user_id', $user->getKey())->where('client_id', $clientId)->firstOrFail();
        }

        Audit::record('billing_purchase.created', $purchase, new: [
            'sku' => $sku->value,
            'amount_kobo' => $purchase->amount_kobo,
            'target_type' => $targetType,
            'target_id' => $targetId,
        ], actor: $user);

        return $purchase;
    }
}
