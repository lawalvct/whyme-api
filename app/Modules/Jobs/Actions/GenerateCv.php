<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\CapabilityStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Enums\CvSource;
use App\Modules\Jobs\Models\Cv;
use App\Modules\Jobs\Models\SeekerProfile;
use App\Modules\Jobs\Services\CvPdfGenerator;
use App\Modules\Jobs\Services\SeekerContentScreening;
use App\Modules\Media\Models\Upload;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Generates a PDF CV from the job seeker's profile and stores it on the private
 * media disk with contact details omitted (JOB02, DEC18, I18N07).
 */
class GenerateCv
{
    public function __construct(
        private readonly SeekerContentScreening $screening,
        private readonly CvPdfGenerator $generator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $user, array $data = []): Cv
    {
        return DB::transaction(function () use ($user, $data) {
            $profile = SeekerProfile::with('location')
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            if (! $profile || ! $profile->hasContentForCv()) {
                throw new ApiException('seeker_profile_incomplete', 422);
            }

            $count = Cv::where('user_id', $user->getKey())->lockForUpdate()->count();
            if ($count >= Cv::MAX_PER_USER) {
                throw new ApiException(
                    'cv_limit_reached',
                    422,
                    message: __('errors.cv_limit_reached', ['limit' => Cv::MAX_PER_USER]),
                    data: ['limit' => Cv::MAX_PER_USER],
                );
            }

            $this->screening->screen($profile);

            $locale = in_array($data['locale'] ?? null, ['en', 'ig'], true)
                ? (string) $data['locale']
                : 'en';

            $pdfBytes = $this->generator->render($user, $profile, $locale);

            $hasDefault = Cv::where('user_id', $user->getKey())->where('is_default', true)->exists();
            $makeDefault = (bool) ($data['is_default'] ?? true) || ! $hasDefault;

            if ($makeDefault) {
                Cv::where('user_id', $user->getKey())->update(['is_default' => false]);
            }

            $title = trim((string) ($data['title'] ?? ''));
            if ($title === '') {
                $title = $profile->headline
                    ? "{$profile->headline} CV"
                    : 'Generated CV ('.now()->format('j M Y').')';
            }

            $cv = new Cv([
                'user_id' => $user->getKey(),
                'upload_id' => null,
                'source' => CvSource::Generated,
                'title' => mb_substr($title, 0, 160),
                'locale' => $locale,
                'mime' => 'application/pdf',
                'size_bytes' => strlen($pdfBytes),
                'is_default' => $makeDefault,
            ]);
            $cv->id = $cv->newUniqueId();
            $cv->storage_path = "cvs/{$user->getKey()}/{$cv->id}.pdf";

            Storage::disk(Upload::DISK)->put($cv->storage_path, $pdfBytes);
            $cv->save();

            $user->capabilities()->firstOrCreate(
                ['capability' => Capability::JobSeeker],
                ['status' => CapabilityStatus::Active, 'activated_at' => now()],
            );

            return $cv;
        });
    }
}
