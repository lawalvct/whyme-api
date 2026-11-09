<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\RefundPolicy;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Trust\Services\ContentGuard;

/**
 * The seller's return and refund policy for a listing, set when creating or editing it.
 * Any change goes back to WHY ME staff for review; buyers see only an approved policy.
 * Contact details and links are refused, as everywhere else (SAF01).
 */
class SaveRefundPolicy
{
    public function __construct(private readonly ContentGuard $guard) {}

    /**
     * @param  array{accepts_returns?: bool|null, return_days?: int|null, conditions?: string|null}|null  $input  null removes the policy
     */
    public function handle(Listing $listing, ?array $input): ?RefundPolicy
    {
        $existing = RefundPolicy::where('listing_id', $listing->getKey())->first();

        if ($input === null) {
            $existing?->delete();

            return null;
        }

        $accepts = (bool) ($input['accepts_returns'] ?? false);
        $days = $accepts ? (int) ($input['return_days'] ?? 0) : null;
        $conditions = trim((string) ($input['conditions'] ?? '')) ?: null;
        if ($accepts && ($days < 1 || $days > 30)) {
            throw ApiException::field('validation_failed', 'refund_policy.return_days');
        }
        if ($conditions !== null && $this->guard->scan($conditions)->isBlocked()) {
            throw new ApiException('content_blocked', 422, fields: ['refund_policy.conditions' => [__('errors.content_blocked')]]);
        }

        $policy = $existing ?? new RefundPolicy;
        $policy->forceFill([
            'listing_id' => $listing->getKey(),
            'accepts_returns' => $accepts,
            'return_days' => $days,
            'conditions' => $conditions,
        ]);
        if (! $policy->exists || $policy->isDirty()) {
            // Changed: WHY ME checks it again before buyers see it.
            $policy->forceFill(['state' => RefundPolicy::PENDING, 'review_note' => null, 'reviewed_by' => null, 'reviewed_at' => null]);
            if ($policy->exists) {
                $policy->version++;
            }
            $policy->save();
        }

        return $policy;
    }
}
