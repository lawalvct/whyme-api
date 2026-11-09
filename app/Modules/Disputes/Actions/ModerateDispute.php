<?php

namespace App\Modules\Disputes\Actions;

use App\Modules\Disputes\Enums\DisputeOutcome;
use App\Modules\Disputes\Enums\DisputeState;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\Admin;
use App\Modules\Orders\Actions\ApplyDisputeToOrder;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What staff with `disputes.resolve` do (DSP03, DSP04): take the case, ask for evidence
 * by a date, review, and decide. Every step is audited and both sides see the outcome
 * and its reason. A moderation action never moves money: refunds and releases are
 * separate, controlled steps (JRN06).
 */
class ModerateDispute
{
    public function __construct(
        private readonly ApplyDisputeToOrder $orders,
        private readonly AddStatement $statements,
    ) {}

    public function assignToMe(Dispute $dispute, Admin $staff): Dispute
    {
        return $this->change($dispute, $staff, 'dispute.assigned', function (Dispute $fresh) use ($staff) {
            $fresh->assigned_to = $staff->getKey();
        });
    }

    /**
     * Asks one or both sides for evidence by a date. The request is shown to both as a WHY ME statement.
     */
    public function requestEvidence(Dispute $dispute, Admin $staff, string $message, CarbonInterface $dueAt): Dispute
    {
        $changed = $this->change($dispute, $staff, 'dispute.evidence_requested', function (Dispute $fresh) use ($staff, $message, $dueAt) {
            $fresh->evidence_due_at = $dueAt;
            $fresh->transition(DisputeState::EvidenceRequested, 'admin', $staff->getKey(), $message, ['due_at' => $dueAt->toIso8601String()]);
        });
        $this->statements->handle($staff, $changed, $message);

        return $changed;
    }

    public function markUnderReview(Dispute $dispute, Admin $staff): Dispute
    {
        return $this->change($dispute, $staff, 'dispute.under_review', function (Dispute $fresh) use ($staff) {
            $fresh->transition(DisputeState::UnderReview, 'admin', $staff->getKey());
        });
    }

    /**
     * The decision. `refundKobo` is required for a partial refund (less than the order total)
     * and is the order total for a full refund. The note is shown to both sides.
     */
    public function resolve(Dispute $dispute, Admin $staff, DisputeOutcome $outcome, ?int $refundKobo, string $note): Dispute
    {
        if (! in_array($outcome, DisputeOutcome::staffChoices(), true)) {
            throw new InvalidArgumentException('Staff cannot resolve a dispute as '.$outcome->value);
        }

        return $this->change($dispute, $staff, 'dispute.resolved', function (Dispute $fresh) use ($staff, $outcome, $refundKobo, $note) {
            $total = $fresh->order->total_kobo;
            $refund = match ($outcome) {
                DisputeOutcome::RefundFull => $total,
                DisputeOutcome::RefundPartial => $refundKobo !== null && $refundKobo > 0 && $refundKobo < $total
                    ? $refundKobo
                    : throw ApiException::field('dispute_refund_invalid', 'refund_kobo'),
                default => null,
            };

            $fresh->outcome = $outcome;
            $fresh->refund_kobo = $refund;
            $fresh->resolution_note = $note;
            $fresh->resolved_by = $staff->getKey();
            $fresh->resolved_at = now();
            $fresh->transition(DisputeState::Resolved, 'admin', $staff->getKey(), $note, ['outcome' => $outcome->value, 'refund_kobo' => $refund]);

            $this->orders->resolve($fresh->order, $outcome->value, $refund, (int) $staff->getKey(), $note, $fresh->getKey());
        });
    }

    /**
     * @param  callable(Dispute): void  $apply
     */
    private function change(Dispute $dispute, Admin $staff, string $auditAction, callable $apply): Dispute
    {
        $changed = DB::transaction(function () use ($dispute, $staff, $auditAction, $apply) {
            $fresh = Dispute::whereKey($dispute->getKey())->lockForUpdate()->firstOrFail();
            if (! $fresh->state->isActive()) {
                throw new ApiException('dispute_closed', 409);
            }

            $old = $fresh->only(['state', 'assigned_to', 'outcome', 'refund_kobo']);
            $apply($fresh);
            $fresh->version++;
            $fresh->save();

            Audit::record($auditAction, $fresh, old: $this->plain($old), new: $this->plain($fresh->only(['state', 'assigned_to', 'outcome', 'refund_kobo', 'resolution_note'])), actor: $staff);

            return $fresh;
        });

        OrderUpdated::dispatch($changed->order);

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function plain(array $values): array
    {
        return array_map(fn ($v) => $v instanceof BackedEnum ? $v->value : $v, $values);
    }
}
