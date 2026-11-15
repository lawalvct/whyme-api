<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\CapabilityStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Http\Resources\SeekerProfileResource;
use App\Modules\Jobs\Models\SeekerProfile;
use App\Modules\Jobs\Services\SeekerContentScreening;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates the signed-in user's job seeker profile (JOB02, DEC18).
 */
class SaveSeekerProfile
{
    public const FIELDS = [
        'location_id',
        'headline',
        'bio',
        'skills',
        'experience',
        'education',
        'discoverable',
    ];

    public function __construct(private readonly SeekerContentScreening $screening) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $user, array $data): SeekerProfile
    {
        return DB::transaction(function () use ($user, $data) {
            $profile = SeekerProfile::where('user_id', $user->getKey())->lockForUpdate()->first();
            $creating = $profile === null;

            if ($creating) {
                $profile = new SeekerProfile(['user_id' => $user->getKey()]);
            } elseif (isset($data['version']) && $profile->version !== (int) $data['version']) {
                throw new ApiException('conflict', 409, data: [
                    'data' => SeekerProfileResource::make($profile->load('location'))->resolve(),
                ]);
            }

            $profile->fill(Arr::only($data, self::FIELDS));
            $this->screening->screen($profile);

            if ($creating) {
                $profile->save();
            } elseif ($profile->isDirty()) {
                $profile->version++;
                $profile->save();
            }

            $user->capabilities()->firstOrCreate(
                ['capability' => Capability::JobSeeker],
                ['status' => CapabilityStatus::Active, 'activated_at' => now()],
            );

            $profile->wasRecentlyCreated = false;

            return $profile->load('location');
        });
    }
}
