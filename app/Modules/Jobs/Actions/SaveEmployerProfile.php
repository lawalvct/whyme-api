<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Catalogue\Services\ContentScreening;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Http\Resources\EmployerProfileResource;
use App\Modules\Jobs\Models\EmployerProfile;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates the signed-in user's employer company profile (JOB01, ACC07).
 */
class SaveEmployerProfile
{
    public const FIELDS = ['company_name', 'location_id', 'about'];

    public function __construct(private readonly ContentScreening $content) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $user, array $data): EmployerProfile
    {
        if (! $user->hasCapability(Capability::Employer)) {
            throw new ApiException('capability_required', 403, data: ['capability' => Capability::Employer->value]);
        }

        return DB::transaction(function () use ($user, $data) {
            $profile = EmployerProfile::where('user_id', $user->getKey())->lockForUpdate()->first();
            $creating = $profile === null;

            if ($creating) {
                $profile = new EmployerProfile(['user_id' => $user->getKey()]);
            } elseif (isset($data['version']) && $profile->version !== (int) $data['version']) {
                throw new ApiException('conflict', 409, data: [
                    'data' => EmployerProfileResource::make($profile->load(['location', 'user.capabilities']))->resolve(),
                ]);
            }

            $profile->fill(Arr::only($data, self::FIELDS));
            $this->content->screen($profile, ['company_name', 'about']);

            if ($creating) {
                $profile->save();
            } elseif ($profile->isDirty()) {
                $profile->version++;
                $profile->save();
            }

            return $profile;
        });
    }
}
