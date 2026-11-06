<?php

namespace App\Modules\Catalogue\Jobs;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Services\ListingMediaPublisher;
use App\Modules\Media\Services\MediaUrls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Storage;

/**
 * Publishes or withdraws a listing's photos after its status or gallery changed.
 * Runs after the commit, and one at a time per listing, so it always acts on the
 * latest saved state.
 */
class SyncListingMedia implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(public readonly string $listingId)
    {
        $this->onQueue('media');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->listingId))->releaseAfter(5)->expireAfter(120)];
    }

    public function handle(ListingMediaPublisher $publisher): void
    {
        $listing = Listing::withTrashed()->with('photos')->find($this->listingId);

        if ($listing === null) {
            Storage::disk(MediaUrls::PUBLIC_DISK)->deleteDirectory(ListingMediaPublisher::directory($this->listingId));

            return;
        }

        $publisher->sync($listing);
    }
}
