<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Actions\Concerns\LocksProfiles;
use App\Modules\Catalogue\Enums\ProfileKind;
use App\Modules\Catalogue\Enums\ProfileStatus;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Catalogue\Services\ContentScreening;
use App\Modules\Catalogue\Support\PhotoLimits;
use App\Modules\Catalogue\Support\ReviewFlags;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Jobs\SyncPublicMedia;
use App\Modules\Media\Services\Gallery;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Features;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Creates the user's business or provider profile, or saves the whole form
 * again (PUT): the apps always send every field, so a replay from the offline
 * outbox is harmless. Updates must carry the version they edited.
 *
 * A published profile whose text or images change is screened again and goes
 * back to review when review is on, the text looks risky, or it has images no
 * moderator has seen (SAF04, SAF06).
 */
class SaveProfile
{
    use LocksProfiles;

    private const SHARED = ['display_name', 'category_id', 'location_id', 'about', 'availability_note'];

    public function __construct(
        private readonly ContentScreening $content,
        private readonly Gallery $gallery,
        private readonly PhotoLimits $limits,
        private readonly Features $features,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated SaveProfileRequest input
     */
    public function handle(User $user, ProfileKind $kind, array $data): Profile
    {
        if (! $user->hasCapability($kind->requiredCapability())) {
            throw new ApiException('capability_required', 403, data: ['capability' => $kind->requiredCapability()->value]);
        }

        return DB::transaction(function () use ($user, $kind, $data) {
            $profile = Profile::where('user_id', $user->getKey())->where('kind', $kind)->lockForUpdate()->first();
            $creating = $profile === null;

            if ($creating) {
                $profile = new Profile(['user_id' => $user->getKey(), 'kind' => $kind]);
            } else {
                // While a moderator is checking it, it can't change under them or be sent again.
                if ($profile->status === ProfileStatus::PendingReview) {
                    throw $this->conflict($profile, 'in_review');
                }
                $this->assertVersion($profile, isset($data['version']) ? (int) $data['version'] : null);
            }

            $fields = [...self::SHARED, ...$kind->ownFields()];
            $profile->fill(Arr::only($data, $fields));
            // Fields of the other kind never stick, whatever the client sent.
            foreach (array_diff(['opening_hours', 'service_area_ids', 'years_experience', 'rate_note'], $kind->ownFields()) as $other) {
                $profile->setAttribute($other, null);
            }

            // A new profile needs its ID before images can be attached to it.
            $textChanged = $profile->isDirty();
            if ($creating) {
                $profile->refreshSearchText();
                $profile->save();
            }

            $imagesChanged = $this->replaceImages($profile, $data);

            if (! $creating) {
                if (! $textChanged && ! $imagesChanged) {
                    return $profile;
                }
                $profile->refreshSearchText();
                if ($profile->status === ProfileStatus::Published) {
                    $this->reviewAgainIfNeeded($profile);
                }
                $profile->version++;
                $profile->save();
            }

            if ($imagesChanged) {
                SyncPublicMedia::after($profile);
            }

            return $profile;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function replaceImages(Profile $profile, array $data): bool
    {
        $changed = false;
        if (array_key_exists('logo_id', $data)) {
            $logo = $data['logo_id'] === null ? [] : [$data['logo_id']];
            $changed = $this->gallery->replace($profile, 'logo', $logo, 1, 'logo_id');
        }
        if (array_key_exists('photo_ids', $data)) {
            $changed = $this->gallery->replace($profile, 'photos', $data['photo_ids'] ?? [], $this->limits->profile($profile->user, $profile->kind), 'photo_ids') || $changed;
        }

        return $changed;
    }

    private function reviewAgainIfNeeded(Profile $profile): void
    {
        $scan = $this->content->screen($profile, ContentScreening::PROFILE_FIELDS);
        $newImages = $this->gallery->needsReview($profile);

        if (! $scan->isAllowed() || $newImages || $this->features->enabled('profiles_require_review')) {
            $profile->status = ProfileStatus::PendingReview;
            $profile->moderation_flags = ReviewFlags::from($scan, $newImages);
            $profile->submitted_at = now();
        }
    }
}
