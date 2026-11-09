<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Catalogue\Actions\CreateListing;
use App\Modules\Catalogue\Actions\PauseListing;
use App\Modules\Catalogue\Actions\RemoveListing;
use App\Modules\Catalogue\Actions\SubmitListing;
use App\Modules\Catalogue\Actions\UpdateListing;
use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Http\Requests\ListingTransitionRequest;
use App\Modules\Catalogue\Http\Requests\StoreListingRequest;
use App\Modules\Catalogue\Http\Requests\UpdateListingRequest;
use App\Modules\Catalogue\Http\Resources\OwnerListingResource;
use App\Modules\Catalogue\Models\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * The seller's own listings. Another seller's listing is a 404, never a 403, so
 * the endpoint can't be used to probe which IDs exist.
 */
class OwnerListingController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'kind' => ['nullable', Rule::enum(ListingKind::class)],
            'status' => ['nullable', Rule::enum(ListingStatus::class)],
        ]);

        $listings = Listing::with(['photos', 'refundPolicy'])->where('seller_id', $request->user()->getKey())
            ->when($filters['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return OwnerListingResource::collection($listings);
    }

    public function store(StoreListingRequest $request, CreateListing $action): JsonResponse
    {
        $listing = $action->handle($request->user(), $request->validated());

        return OwnerListingResource::make($listing)->response()->setStatusCode($listing->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, string $listing): OwnerListingResource
    {
        return OwnerListingResource::make($this->own($request, $listing));
    }

    public function update(UpdateListingRequest $request, string $listing, UpdateListing $action): OwnerListingResource
    {
        return OwnerListingResource::make($action->handle($this->own($request, $listing), $request->validated()));
    }

    public function submit(ListingTransitionRequest $request, string $listing, SubmitListing $action): OwnerListingResource
    {
        return OwnerListingResource::make(
            $action->handle($request->user(), $this->own($request, $listing), (int) $request->validated('version')),
        );
    }

    public function pause(ListingTransitionRequest $request, string $listing, PauseListing $action): OwnerListingResource
    {
        return OwnerListingResource::make($action->handle($this->own($request, $listing), (int) $request->validated('version')));
    }

    public function destroy(Request $request, string $listing, RemoveListing $action): Response
    {
        $action->handle($request->user(), $this->own($request, $listing));

        return response()->noContent();
    }

    private function own(Request $request, string $id): Listing
    {
        return Listing::where('seller_id', $request->user()->getKey())->findOrFail($id);
    }
}
