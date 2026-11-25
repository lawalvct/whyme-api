<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\VerificationState;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Staff verify a seller, service provider or employer after checking them outside the app
 * (STA02, LST-12 until document upload exists), or take the verification back. Verified
 * shows the badge on their page, listings and jobs, and lets WHY ME release a seller's money
 * when `payouts.require_verified_seller` is on. The note says what was checked; it is kept
 * in the audit log, never shown to the person. Setting the state it already has does nothing.
 */
class SetCapabilityVerification
{
    public function handle(UserCapability $capability, VerificationState $state, Admin $admin, string $note): UserCapability
    {
        if (! in_array($state, [VerificationState::Verified, VerificationState::Unverified], true)) {
            throw new \InvalidArgumentException('Staff set verified or unverified only.');
        }
        if ($capability->capability === Capability::JobSeeker) {
            throw new ApiException('invalid_transition', 409);
        }

        $old = null;
        $updated = DB::transaction(function () use ($capability, $state, &$old) {
            $fresh = UserCapability::whereKey($capability->getKey())->lockForUpdate()->firstOrFail();
            if ($fresh->verification_state === $state) {
                return $fresh;
            }

            $old = $fresh->verification_state;
            $fresh->forceFill(['verification_state' => $state])->save();

            return $fresh;
        });

        if ($old !== null) {
            Audit::record(
                $state === VerificationState::Verified ? 'user.capability_verified' : 'user.capability_unverified',
                $updated,
                ['verification_state' => $old->value],
                ['verification_state' => $state->value, 'capability' => $updated->capability->value, 'user_id' => $updated->user_id, 'note' => trim($note)],
                $admin,
            );
        }

        return $updated;
    }
}
