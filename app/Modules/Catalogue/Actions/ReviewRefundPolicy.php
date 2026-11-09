<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Models\RefundPolicy;
use App\Modules\Identity\Models\Admin;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Staff approve a seller's refund policy (buyers then see it) or reject it with a reason the
 * seller sees. Only the version staff were looking at can be decided, and it's audited.
 */
class ReviewRefundPolicy
{
    public function approve(RefundPolicy $policy, Admin $staff, int $version): RefundPolicy
    {
        return $this->decide($policy, $staff, $version, RefundPolicy::APPROVED, null);
    }

    public function reject(RefundPolicy $policy, Admin $staff, int $version, string $reason): RefundPolicy
    {
        return $this->decide($policy, $staff, $version, RefundPolicy::REJECTED, $reason);
    }

    private function decide(RefundPolicy $policy, Admin $staff, int $version, string $state, ?string $reason): RefundPolicy
    {
        if (! $staff->can('moderation.review')) {
            throw new ApiException('forbidden', 403);
        }

        return DB::transaction(function () use ($policy, $staff, $version, $state, $reason) {
            $fresh = RefundPolicy::whereKey($policy->getKey())->lockForUpdate()->firstOrFail();
            // The seller changed it while staff were reading: look again.
            if ($fresh->version !== $version) {
                throw new ApiException('conflict', 409);
            }

            $old = $fresh->only(['state', 'review_note']);
            $fresh->forceFill([
                'state' => $state,
                'review_note' => $reason,
                'reviewed_by' => $staff->getKey(),
                'reviewed_at' => now(),
            ])->save();
            Audit::record('refund_policy.'.$state, $fresh, old: $old, new: ['state' => $state, 'review_note' => $reason] + $fresh->terms(), actor: $staff);

            return $fresh;
        });
    }
}
