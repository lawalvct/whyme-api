<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Identity\Contracts\AccountClosure;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Enums\ApplicationStatus;
use App\Modules\Jobs\Enums\CvSource;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\Application;
use App\Modules\Jobs\Models\Cv;
use App\Modules\Jobs\Models\SeekerProfile;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Media\Models\Upload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Jobs when an account is deleted. As an applicant: open applications are withdrawn, and the job
 * seeker profile and every CV file are deleted (employers then see "Withdrawn", without the CV).
 * As an employer: open jobs are closed. The company profile and past applications stay as the
 * hiring record, without the applicant's CV.
 */
class JobsAccountClosure implements AccountClosure
{
    private const APPLICATION_OPEN = [ApplicationStatus::Held, ApplicationStatus::Applied, ApplicationStatus::Reviewing, ApplicationStatus::Shortlisted];

    private const VACANCY_OPEN = [VacancyStatus::Draft, VacancyStatus::PendingReview, VacancyStatus::Published];

    public function blockers(User $user): array
    {
        return [];
    }

    public function close(User $user): void
    {
        Application::where('applicant_id', $user->getKey())->whereIn('status', self::APPLICATION_OPEN)
            ->update(['status' => ApplicationStatus::Withdrawn->value]);

        Vacancy::where('employer_id', $user->getKey())->whereIn('status', self::VACANCY_OPEN)->lockForUpdate()->get()
            ->each(function (Vacancy $vacancy) {
                $vacancy->status = VacancyStatus::Closed;
                $vacancy->save();
            });

        Cv::with('upload')->where('user_id', $user->getKey())->get()->each(function (Cv $cv) {
            $upload = $cv->upload;
            $path = $cv->storage_path;
            $source = $cv->source;
            $cv->delete();
            // Delete the files after the commit, so a rollback never leaves a record without its file.
            DB::afterCommit(function () use ($upload, $path, $source) {
                if ($source === CvSource::Generated) {
                    Storage::disk(Upload::DISK)->delete($path);
                } elseif ($upload) {
                    $upload->deleteFiles();
                    $upload->delete();
                }
            });
        });

        SeekerProfile::where('user_id', $user->getKey())->delete();
    }
}
