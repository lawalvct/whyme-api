<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Actions\SaveEmployerProfile;
use App\Modules\Jobs\Http\Requests\SaveEmployerProfileRequest;
use App\Modules\Jobs\Http\Resources\EmployerProfileResource;
use App\Modules\Jobs\Models\EmployerProfile;
use App\Modules\Jobs\Services\JobEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployerProfileController
{
    public function show(Request $request, JobEntitlementService $entitlements): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $profile = EmployerProfile::with(['location', 'user.capabilities'])
            ->where('user_id', $user->getKey())
            ->first();

        return response()->json([
            'data' => [
                'profile' => $profile ? EmployerProfileResource::make($profile) : null,
                'entitlement' => $entitlements->summaryFor($user),
            ],
        ]);
    }

    public function save(
        SaveEmployerProfileRequest $request,
        SaveEmployerProfile $action,
        JobEntitlementService $entitlements,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $profile = $action->handle($user, $request->validated())->load(['location', 'user.capabilities']);

        return response()->json([
            'data' => [
                'profile' => EmployerProfileResource::make($profile),
                'entitlement' => $entitlements->summaryFor($user),
            ],
        ]);
    }
}
