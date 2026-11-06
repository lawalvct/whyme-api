<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Actions\Concerns\LocksListings;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Services\ListingScreening;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Features;
use App\Modules\Platform\Support\SearchText;
use App\Modules\Taxonomy\Models\Category;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Owner edits. A published listing whose public text changes is screened again,
 * and goes back to review when review is on or the text looks risky (LST06).
 */
class UpdateListing
{
    use LocksListings;

    private const EDITABLE = [
        'category_id', 'location_id', 'title', 'description', 'price_kobo', 'quantity',
        'fulfilment', 'service_area_ids', 'availability_note',
    ];

    public function __construct(
        private readonly ListingScreening $content,
        private readonly Features $features,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated UpdateListingRequest input (includes version)
     */
    public function handle(Listing $listing, array $data): Listing
    {
        return DB::transaction(function () use ($listing, $data) {
            $fresh = $this->lockFresh($listing);
            $this->assertVersion($fresh, (int) $data['version']);

            $changes = Arr::only($data, self::EDITABLE);
            if (isset($changes['category_id'])) {
                $this->assertCategoryMatches($fresh, (int) $changes['category_id']);
            }

            $fresh->fill($changes);
            if (! $fresh->isDirty()) {
                return $fresh;
            }

            $fresh->search_text = SearchText::from($fresh->title, $fresh->description);

            if ($fresh->status === ListingStatus::Published) {
                $scan = $this->content->screen($fresh);
                if (! $scan->isAllowed() || $this->features->enabled('listings_require_review')) {
                    $fresh->status = ListingStatus::PendingReview;
                    $fresh->moderation_flags = $scan->reasons ?: null;
                    $fresh->submitted_at = now();
                }
            }

            $fresh->version++;
            $fresh->save();

            return $fresh;
        });
    }

    private function assertCategoryMatches(Listing $listing, int $categoryId): void
    {
        $matches = Category::whereKey($categoryId)
            ->where('type', $listing->kind->categoryType())
            ->where('is_active', true)
            ->exists();

        if (! $matches) {
            throw ApiException::field('validation_failed', 'category_id');
        }
    }
}
