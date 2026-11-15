<?php

namespace App\Modules\Requests\Actions;

use App\Modules\Identity\Models\Admin;
use App\Modules\Media\Services\Gallery;
use App\Modules\Platform\Services\Audit;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Events\ServiceRequestUpdated;
use App\Modules\Requests\Models\ServiceRequest;
use Illuminate\Support\Facades\DB;

/**
 * A moderator decides on a held service request (SAF05): deliver it to the
 * provider (`submitted`), or refuse it (`rejected`) with a reason the customer
 * sees. Deciding twice does nothing.
 */
class ReviewServiceRequest
{
    public function __construct(private readonly Gallery $photos) {}

    public function approve(ServiceRequest $serviceRequest, Admin $moderator): ServiceRequest
    {
        $changed = false;
        $updated = DB::transaction(function () use ($serviceRequest, $moderator, &$changed) {
            $fresh = ServiceRequest::whereKey($serviceRequest->getKey())->lockForUpdate()->firstOrFail();
            if ($fresh->status !== RequestStatus::Held) {
                return $fresh;
            }

            $fresh->transition(RequestStatus::Submitted, 'admin', (string) $moderator->getKey());
            $fresh->forceFill([
                'reviewed_by' => $moderator->getKey(),
                'reviewed_at' => now(),
                'version' => $fresh->version + 1,
            ])->save();

            $this->photos->approve($fresh);
            $changed = true;

            return $fresh;
        });

        if ($changed) {
            ServiceRequestUpdated::dispatch($updated);
            Audit::record('service_request.approved', $updated, actor: $moderator);
        }

        return $updated;
    }

    public function reject(ServiceRequest $serviceRequest, Admin $moderator, string $reason): ServiceRequest
    {
        $changed = false;
        $updated = DB::transaction(function () use ($serviceRequest, $moderator, $reason, &$changed) {
            $fresh = ServiceRequest::whereKey($serviceRequest->getKey())->lockForUpdate()->firstOrFail();
            if ($fresh->status !== RequestStatus::Held) {
                return $fresh;
            }

            $fresh->transition(RequestStatus::Rejected, 'admin', (string) $moderator->getKey(), $reason);
            $fresh->forceFill([
                'rejection_reason' => $reason,
                'reviewed_by' => $moderator->getKey(),
                'reviewed_at' => now(),
                'version' => $fresh->version + 1,
            ])->save();
            $changed = true;

            return $fresh;
        });

        if ($changed) {
            ServiceRequestUpdated::dispatch($updated);
            Audit::record('service_request.rejected', $updated, new: ['reason' => $reason], actor: $moderator);
        }

        return $updated;
    }
}
