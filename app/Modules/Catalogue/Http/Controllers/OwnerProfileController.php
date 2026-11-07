<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Catalogue\Actions\SaveProfile;
use App\Modules\Catalogue\Actions\SubmitProfile;
use App\Modules\Catalogue\Enums\ProfileKind;
use App\Modules\Catalogue\Http\Requests\ListingTransitionRequest;
use App\Modules\Catalogue\Http\Requests\SaveProfileRequest;
use App\Modules\Catalogue\Http\Resources\OwnerProfileResource;
use App\Modules\Catalogue\Models\Profile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The signed-in user's business and provider profiles, addressed by kind
 * (`business` or `provider`): each user has at most one of each.
 */
class OwnerProfileController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return OwnerProfileResource::collection(
            Profile::with(['media', 'user.capabilities'])->where('user_id', $request->user()->getKey())->orderBy('kind')->get(),
        );
    }

    public function show(Request $request, ProfileKind $kind): OwnerProfileResource
    {
        return OwnerProfileResource::make($this->own($request, $kind));
    }

    /**
     * Create the profile, or save the whole form again. Send `version` once it exists.
     */
    public function save(SaveProfileRequest $request, SaveProfile $action): JsonResponse
    {
        $profile = $action->handle($request->user(), $request->kind(), $request->validated());

        return OwnerProfileResource::make($profile->load(['media', 'user.capabilities']))
            ->response()
            ->setStatusCode($profile->wasRecentlyCreated ? 201 : 200);
    }

    public function submit(ListingTransitionRequest $request, ProfileKind $kind, SubmitProfile $action): OwnerProfileResource
    {
        $profile = $action->handle($request->user(), $this->own($request, $kind), (int) $request->validated('version'));

        return OwnerProfileResource::make($profile->load(['media', 'user.capabilities']));
    }

    private function own(Request $request, ProfileKind $kind): Profile
    {
        return Profile::with(['media', 'user.capabilities'])
            ->where('user_id', $request->user()->getKey())
            ->where('kind', $kind)
            ->firstOrFail();
    }
}
