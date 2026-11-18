<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Http\Requests\UpdateNotificationPreferencesRequest;
use App\Modules\Notifications\Http\Resources\NotificationResource;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Platform\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The in-app inbox (NOT01, NOT02): the record of everything WHY ME told the person, available
 * whether or not a text or push ever arrived (AT52). Plus the optional categories they can turn off.
 */
class NotificationController
{
    /** Newest first, 20 at a time (cursor). */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();
        $page = UserNotification::where('user_id', $user->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return NotificationResource::collection($page);
    }

    public function unread(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $count = UserNotification::where('user_id', $user->getKey())->whereNull('read_at')->count();

        return response()->json(['data' => ['count' => $count]]);
    }

    public function markRead(Request $request, string $notification): NotificationResource
    {
        /** @var User $user */
        $user = $request->user();
        $found = UserNotification::where('user_id', $user->getKey())->findOrFail($notification);
        if ($found->read_at === null) {
            $found->forceFill(['read_at' => now()])->save();
        }

        return NotificationResource::make($found);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        UserNotification::where('user_id', $user->getKey())->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['count' => 0]]);
    }

    public function preferences(Request $request, Settings $settings): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->present(NotificationPreference::for($user->getKey()), $settings)]);
    }

    public function updatePreferences(UpdateNotificationPreferencesRequest $request, Settings $settings): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $preferences = NotificationPreference::for($user->getKey());
        $preferences->forceFill($request->validated() + ['updated_at' => now()])->save();

        return response()->json(['data' => $this->present($preferences->fresh() ?? $preferences, $settings)]);
    }

    /**
     * @return array{requests: bool, jobs: bool, listings: bool, plans: bool, sms: bool, sms_available: bool}
     */
    private function present(NotificationPreference $preferences, Settings $settings): array
    {
        return [
            'requests' => (bool) $preferences->requests,
            'jobs' => (bool) $preferences->jobs,
            'listings' => (bool) $preferences->listings,
            'plans' => (bool) $preferences->plans,
            'sms' => (bool) $preferences->sms,
            /** WHY ME has text messages switched on for essential notices. */
            'sms_available' => (bool) $settings->get('notifications.sms_enabled', false),
        ];
    }
}
