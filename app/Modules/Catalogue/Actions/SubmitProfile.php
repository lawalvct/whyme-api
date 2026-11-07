<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Actions\Concerns\LocksProfiles;
use App\Modules\Catalogue\Enums\ProfileStatus;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Catalogue\Services\ContentScreening;
use App\Modules\Catalogue\Support\ReviewFlags;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Services\Gallery;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use App\Modules\Platform\Services\Features;
use Illuminate\Support\Facades\DB;

/**
 * Publishes a draft or rejected profile. Clear contact or payment details are
 * refused; risky text, unseen images, or review being on (the default) send it
 * to moderators. Images still processing make the outbox retry (OFF05).
 */
class SubmitProfile
{
    use LocksProfiles;

    public function __construct(
        private readonly ContentScreening $content,
        private readonly Gallery $gallery,
        private readonly Features $features,
    ) {}

    public function handle(User $user, Profile $profile, int $version): Profile
    {
        $profile = DB::transaction(function () use ($user, $profile, $version) {
            $fresh = $this->lockFresh($profile);
            $this->assertVersion($fresh, $version);

            if (! $fresh->status->canSubmit()) {
                throw $this->conflict($fresh, 'invalid_transition');
            }
            if (! $user->fresh()->hasCapability($fresh->kind->requiredCapability())) {
                throw new ApiException('capability_required', 403, data: ['capability' => $fresh->kind->requiredCapability()->value]);
            }
            if (mb_strlen(trim((string) $fresh->about)) < 20) {
                throw new ApiException('profile_incomplete', 422, fields: ['about' => [__('errors.profile_incomplete')]]);
            }

            $this->gallery->assertSubmittable($fresh);
            $scan = $this->content->screen($fresh, ContentScreening::PROFILE_FIELDS);
            $newImages = $this->gallery->needsReview($fresh);
            $needsReview = ! $scan->isAllowed() || $newImages || $this->features->enabled('profiles_require_review');

            $fresh->status = $needsReview ? ProfileStatus::PendingReview : ProfileStatus::Published;
            $fresh->moderation_flags = ReviewFlags::from($scan, $newImages);
            $fresh->status_reason = null;
            $fresh->submitted_at = now();
            $fresh->published_at = $needsReview ? $fresh->published_at : now();
            $fresh->version++;
            $fresh->save();

            return $fresh;
        });

        Audit::record('profile.submitted', $profile, new: ['status' => $profile->status->value], actor: $user);

        return $profile;
    }
}
