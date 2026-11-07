<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Actions\Concerns\LocksProfiles;
use App\Modules\Catalogue\Enums\ProfileStatus;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Identity\Models\Admin;
use App\Modules\Media\Services\Gallery;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Moderator decisions on profiles, with a reason the owner sees and an audit
 * entry (SAF06, SAF11). Publishing means the moderator has seen the images, so
 * they are approved for the public disk.
 */
class ModerateProfile
{
    use LocksProfiles;

    public function __construct(private readonly Gallery $gallery) {}

    public function approve(Profile $profile, Admin $moderator): Profile
    {
        return $this->transition($profile, $moderator, [ProfileStatus::PendingReview], ProfileStatus::Published, null, 'profile.approved');
    }

    public function reject(Profile $profile, Admin $moderator, string $reason): Profile
    {
        return $this->transition($profile, $moderator, [ProfileStatus::PendingReview], ProfileStatus::Rejected, $reason, 'profile.rejected');
    }

    public function hide(Profile $profile, Admin $moderator, string $reason): Profile
    {
        return $this->transition($profile, $moderator, [ProfileStatus::Published, ProfileStatus::PendingReview], ProfileStatus::Hidden, $reason, 'profile.hidden');
    }

    /** Undo a mistaken hide, with the correction recorded (SAF11). */
    public function restore(Profile $profile, Admin $moderator): Profile
    {
        return $this->transition($profile, $moderator, [ProfileStatus::Hidden], ProfileStatus::Published, null, 'profile.restored');
    }

    /**
     * @param  list<ProfileStatus>  $from
     */
    private function transition(Profile $profile, Admin $moderator, array $from, ProfileStatus $to, ?string $reason, string $action): Profile
    {
        [$fresh, $old] = DB::transaction(function () use ($profile, $from, $to, $reason) {
            $fresh = $this->lockFresh($profile);

            if (! in_array($fresh->status, $from, true)) {
                throw new ApiException('invalid_transition', 409);
            }

            if ($to === ProfileStatus::Published) {
                if ($this->gallery->hasProcessing($fresh)) {
                    throw new ApiException('photos_processing', 425, retryable: true);
                }
                $this->gallery->approve($fresh);
                $fresh->published_at = now();
            }

            $old = $fresh->status;
            $fresh->status = $to;
            $fresh->status_reason = $reason;
            $fresh->version++;
            $fresh->save();

            return [$fresh, $old];
        });

        Audit::record($action, $fresh, ['status' => $old->value], ['status' => $to->value, 'reason' => $reason], $moderator);

        return $fresh;
    }
}
