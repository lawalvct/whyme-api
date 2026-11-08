<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Models\Listing;

/**
 * Takes sold units off a listing's stock when an order is paid (ORD02). Listings without
 * a stock count always succeed. Returns false when not enough was left; nothing changes then.
 * The listing's edit version is left alone, so a seller editing it isn't told it "changed elsewhere".
 */
class TakeStock
{
    public function handle(string $listingId, int $quantity): bool
    {
        $stock = Listing::withTrashed()->whereKey($listingId)->value('quantity');
        if ($stock === null) {
            return true;
        }

        return Listing::withTrashed()
            ->whereKey($listingId)
            ->where('quantity', '>=', $quantity)
            ->decrement('quantity', $quantity) > 0;
    }
}
