<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Models\Admin;
use App\Modules\Jobs\Enums\ApplicationStatus;
use App\Modules\Jobs\Models\Application;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * A moderator decides on an application whose cover note ContentGuard held (JOB03, SAF05):
 * deliver it to the employer (`applied`, and the employer is notified), or refuse it
 * (`refused`) with a reason the applicant sees. A refused application never reaches the
 * employer. Deciding twice does nothing.
 */
class ReviewHeldApplication
{
    public function deliver(Application $application, Admin $moderator): Application
    {
        return $this->decide($application, $moderator, ApplicationStatus::Applied, null);
    }

    public function refuse(Application $application, Admin $moderator, string $reason): Application
    {
        return $this->decide($application, $moderator, ApplicationStatus::Refused, trim($reason));
    }

    private function decide(Application $application, Admin $moderator, ApplicationStatus $to, ?string $reason): Application
    {
        $changed = false;
        $updated = DB::transaction(function () use ($application, $moderator, $to, $reason, &$changed) {
            $fresh = Application::whereKey($application->getKey())->lockForUpdate()->firstOrFail();
            if ($fresh->status !== ApplicationStatus::Held) {
                return $fresh;
            }

            $fresh->transition($to, 'admin', (string) $moderator->getKey(), $reason);
            $fresh->forceFill([
                'status_note' => $reason,
                'decided_at' => $to === ApplicationStatus::Refused ? now() : null,
                'version' => $fresh->version + 1,
            ])->save();
            $changed = true;

            return $fresh;
        });

        if ($changed) {
            Audit::record(
                $to === ApplicationStatus::Applied ? 'application.delivered' : 'application.refused',
                $updated,
                ['status' => ApplicationStatus::Held->value],
                ['status' => $to->value, 'reason' => $reason],
                $moderator,
            );
        }

        return $updated;
    }
}
