<?php

namespace App\Modules\Monetisation\Http\Controllers;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Identity\Models\User;
use App\Modules\Monetisation\Actions\ChooseListingsToKeepLive;
use App\Modules\Monetisation\Actions\CreateBillingPurchase;
use App\Modules\Monetisation\Actions\PayForBillingPurchase;
use App\Modules\Monetisation\Http\Requests\CreateBillingPurchaseRequest;
use App\Modules\Monetisation\Http\Requests\KeepListingsRequest;
use App\Modules\Monetisation\Http\Resources\BillingPurchaseResource;
use App\Modules\Monetisation\Http\Resources\FeaturedPlacementResource;
use App\Modules\Monetisation\Http\Resources\SubscriptionResource;
use App\Modules\Monetisation\Models\BillingPurchase;
use App\Modules\Monetisation\Models\FeaturedPlacement;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Monetisation\Services\BillingCatalog;
use App\Modules\Payments\Actions\CheckCollection;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Models\PaymentIntent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Website Business Center endpoints for digital feature purchases, plans,
 * featured placements, and job post credits (MON01–MON06, PAY03, AT43–AT46).
 */
class BillingController
{
    public function catalog(BillingCatalog $catalog): JsonResponse
    {
        return response()->json([
            'data' => [
                'items' => $catalog->items(),
            ],
        ]);
    }

    public function overview(Request $request, BillingCatalog $catalog): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $subscriptions = Subscription::where('user_id', $user->getKey())
            ->orderByDesc('ends_at')
            ->limit(20)
            ->get();

        $placements = FeaturedPlacement::with('listing')
            ->where('user_id', $user->getKey())
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $purchases = BillingPurchase::with('latestPayment')
            ->where('user_id', $user->getKey())
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return response()->json([
            'data' => [
                'catalog' => $catalog->items(),
                'summary' => $catalog->summaryFor($user),
                'subscriptions' => SubscriptionResource::collection($subscriptions)->resolve($request),
                'featured_placements' => FeaturedPlacementResource::collection($placements)->resolve($request),
                'purchases' => BillingPurchaseResource::collection($purchases)->resolve($request),
            ],
        ]);
    }

    public function purchase(
        CreateBillingPurchaseRequest $request,
        CreateBillingPurchase $create,
        PayForBillingPurchase $pay,
        BillingCatalog $catalog,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $validated['platform'] = (string) $request->header('X-Platform', 'web');

        $purchase = $create->handle($user, $validated);
        $intent = $pay->handle($user, $purchase, $validated['gateway'] ?? 'paystack');

        return response()->json([
            'data' => [
                'checkout_url' => $intent->state === PaymentState::AwaitingPayment ? $intent->checkout_url : null,
                'reference' => $intent->id,
                'purchase' => BillingPurchaseResource::make($purchase->fresh()->load('latestPayment'))->resolve($request),
                'summary' => $catalog->summaryFor($user->fresh()),
            ],
        ]);
    }

    public function checkPurchase(
        Request $request,
        string $purchase,
        CheckCollection $check,
        BillingCatalog $catalog,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $found = BillingPurchase::where('user_id', $user->getKey())->findOrFail($purchase);

        $intent = PaymentIntent::forPayable('billing_purchase', $found->getKey())->latest('id')->first();
        if ($intent !== null && $intent->state->isOpen()) {
            $check->handle($intent, 'return');
        }

        return response()->json([
            'data' => [
                'purchase' => BillingPurchaseResource::make($found->fresh()->load('latestPayment'))->resolve($request),
                'summary' => $catalog->summaryFor($user->fresh()),
            ],
        ]);
    }

    public function keepListings(
        KeepListingsRequest $request,
        ChooseListingsToKeepLive $action,
        BillingCatalog $catalog,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $kind = ListingKind::from((string) $request->validated('kind'));
        /** @var list<string> $ids */
        $ids = $request->validated('listing_ids');

        $result = $action->handle($user, $kind, $ids);

        return response()->json([
            'data' => $result + [
                'summary' => $catalog->summaryFor($user->fresh()),
            ],
        ]);
    }
}
