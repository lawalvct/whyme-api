<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Actions\ActivateCapability;
use App\Modules\Identity\Actions\ChangePassword;
use App\Modules\Identity\Actions\DeleteAccount;
use App\Modules\Identity\Actions\UpdateProfile;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Http\Requests\AcceptTermsRequest;
use App\Modules\Identity\Http\Requests\ActivateCapabilityRequest;
use App\Modules\Identity\Http\Requests\ChangePasswordRequest;
use App\Modules\Identity\Http\Requests\DeleteAccountRequest;
use App\Modules\Identity\Http\Requests\UpdateProfileRequest;
use App\Modules\Identity\Http\Resources\CapabilityResource;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Identity\Services\TermsAcceptances;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The signed-in user's own account and capabilities (ACC07, ACC08).
 */
class MeController
{
    public function show(Request $request): UserResource
    {
        return UserResource::make($request->user()->load('capabilities'));
    }

    public function update(UpdateProfileRequest $request, UpdateProfile $action): UserResource
    {
        return UserResource::make($action->handle($request->user(), $request->validated())->load('capabilities'));
    }

    /**
     * Accepts the current Platform Terms (after sign-up, when a new version is published). The
     * version in the request must still be the current one: a person who was shown an older text
     * is told to read the new one first.
     */
    public function acceptTerms(AcceptTermsRequest $request, TermsAcceptances $terms): UserResource
    {
        $current = $terms->current((string) $request->validated('type'));
        if ($current === null || $current->version !== $request->validated('version')) {
            throw new ApiException('terms_changed', 409);
        }
        $terms->accept($request->user());

        return UserResource::make($request->user()->load('capabilities'));
    }

    /**
     * Changes the password with the current one; every other session is signed out.
     */
    public function changePassword(ChangePasswordRequest $request, ChangePassword $action): Response
    {
        $token = $request->user()->currentAccessToken();
        $action->handle(
            $request->user(),
            (string) $request->validated('current_password'),
            (string) $request->validated('password'),
            $token instanceof PersonalAccessToken ? $token : null,
        );

        return response()->noContent();
    }

    /**
     * Whether the account can be deleted now, and if not what must be finished first.
     *
     * @return array{data: array{can_delete: bool, blockers: array<string, int>}}
     */
    public function deletion(Request $request, DeleteAccount $action): array
    {
        $blockers = $action->blockers($request->user());

        return ['data' => ['can_delete' => $blockers === [], 'blockers' => (object) $blockers]];
    }

    /**
     * Deletes the account (needs the password). 409 `account_deletion_blocked` lists what is still open.
     */
    public function destroy(DeleteAccountRequest $request, DeleteAccount $action): Response
    {
        $action->handle($request->user(), (string) $request->validated('password'));

        return response()->noContent();
    }

    public function activateCapability(ActivateCapabilityRequest $request, ActivateCapability $action): JsonResponse
    {
        $result = $action->handle(
            $request->user(),
            Capability::from($request->validated('capability')),
            $request->validated('terms_version_id'),
            $request,
        );

        return CapabilityResource::make($result['capability'])
            ->response()
            ->setStatusCode($result['created'] ? 201 : 200);
    }
}
