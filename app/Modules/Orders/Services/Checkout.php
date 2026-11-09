<?php

namespace App\Modules\Orders\Services;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Features;
use App\Modules\Platform\Services\Settings;
use Illuminate\Support\Facades\App;

/**
 * The rules for buying a product (JRN01, ORD01–ORD03, FIN07): what can be bought,
 * by whom, how, and for how much. Totals come from here only; apps send intent
 * (listing, quantity, pickup or delivery), never amounts (docs/01 §5.4).
 */
class Checkout
{
    /** One vendor, one listing per order at launch (ORD02); a sane cap on quantity. */
    public const MAX_QUANTITY = 99;

    public function __construct(
        private readonly Features $features,
        private readonly Settings $settings,
    ) {}

    /**
     * WHY ME's commission on a sale at today's rate (Platform decisions, MON07). The order keeps
     * it, so a later change of rate never touches orders already placed. Rounded half up.
     */
    public function commissionFor(int $subtotalKobo): int
    {
        $bps = max(0, (int) $this->settings->get('orders.commission_bps', 0));

        return intdiv($subtotalKobo * $bps + 5_000, 10_000);
    }

    /**
     * Checkout is open: switched on by the owner (Gate 2) and buyer terms published.
     */
    public function terms(): TermsVersion
    {
        $terms = TermsVersion::published()
            ->where('type', TermsVersion::TYPE_BUYER)
            ->whereIn('locale', array_unique([App::getLocale(), 'en']))
            ->orderByRaw('locale = ? desc', [App::getLocale()])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->first();

        if (! $this->features->enabled('protected_checkout_enabled') || $terms === null) {
            throw new ApiException('checkout_unavailable', 403);
        }

        return $terms;
    }

    /**
     * A published, priced product from someone else.
     */
    public function listing(User $buyer, string $listingId): Listing
    {
        $listing = Listing::published()->with(['seller', 'category', 'location', 'photos', 'sellerProfiles', 'refundPolicy'])->find($listingId);

        if ($listing === null) {
            throw ApiException::field('listing_unavailable', 'listing_id', 409);
        }
        if ($listing->kind !== ListingKind::Product || ! $listing->price_kobo) {
            // Services are paid through an accepted quote (JRN02), not a fixed price.
            throw ApiException::field('not_buyable', 'listing_id');
        }
        if ($listing->seller_id === $buyer->getKey()) {
            throw ApiException::field('cannot_buy_own', 'listing_id');
        }

        return $listing;
    }

    /**
     * The amounts the buyer agrees to. Delivery is arranged by the seller at no extra
     * charge for now, and there is no buyer fee: both wait for the owner's pricing (MON07, DEC09).
     *
     * @param  'pickup'|'delivery'  $method
     * @return array{listing_id: string, title: string, quantity: int, available_quantity: int|null, fulfilment_method: string, fulfilment_options: list<string>, unit_price_kobo: int, subtotal_kobo: int, delivery_fee_kobo: int, buyer_fee_kobo: int, total_kobo: int, currency: string}
     */
    public function quote(Listing $listing, int $quantity, string $method): array
    {
        $options = $this->fulfilmentOptions($listing);
        if (! in_array($method, $options, true)) {
            throw ApiException::field('fulfilment_not_offered', 'fulfilment_method');
        }
        if ($listing->quantity !== null && $listing->quantity < $quantity) {
            throw new ApiException('not_enough_stock', 409, fields: ['quantity' => [__('errors.not_enough_stock')]], data: ['available_quantity' => $listing->quantity]);
        }

        $unit = (int) $listing->price_kobo;
        $subtotal = $unit * $quantity;
        $delivery = 0;
        $buyerFee = 0;

        return [
            'listing_id' => $listing->id,
            'title' => $listing->title,
            'quantity' => $quantity,
            'available_quantity' => $listing->quantity,
            'fulfilment_method' => $method,
            'fulfilment_options' => $options,
            'unit_price_kobo' => $unit,
            'subtotal_kobo' => $subtotal,
            'delivery_fee_kobo' => $delivery,
            'buyer_fee_kobo' => $buyerFee,
            'total_kobo' => $subtotal + $delivery + $buyerFee,
            'currency' => $listing->currency,
        ];
    }

    /**
     * @return list<string>
     */
    public function fulfilmentOptions(Listing $listing): array
    {
        $options = array_values(array_intersect(['pickup', 'delivery'], $listing->fulfilment ?? []));

        return $options === [] ? ['pickup'] : $options;
    }
}
