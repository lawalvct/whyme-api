<?php

namespace App\Modules\Requests\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Requests\Enums\QuoteStatus;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Events\ServiceRequestUpdated;
use App\Modules\Requests\Http\Resources\ServiceRequestResource;
use App\Modules\Requests\Models\ServiceRequest;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Customer and provider steps on a service request (REQ02, PRD §5).
 *
 * Each step locks the row, checks the actor, checks the version the person was
 * looking at, and logs an event. Repeating an action that already took place
 * changes nothing and returns the current request (STA01).
 *
 * Once work is `in_progress`, neither side can cancel in-app (plan default #1).
 */
class ChangeServiceRequestState
{
    /**
     * @var array<string, array{actor: 'customer'|'provider', from: list<RequestStatus>, to: RequestStatus}>
     */
    private const RULES = [
        // Provider
        'accept' => [
            'actor' => 'provider',
            'from' => [RequestStatus::Submitted],
            'to' => RequestStatus::Accepted,
        ],
        'decline' => [
            'actor' => 'provider',
            'from' => [RequestStatus::Submitted, RequestStatus::Accepted],
            'to' => RequestStatus::Declined,
        ],
        'start' => [
            'actor' => 'provider',
            'from' => [RequestStatus::Accepted],
            'to' => RequestStatus::InProgress,
        ],
        'complete' => [
            'actor' => 'provider',
            'from' => [RequestStatus::Accepted, RequestStatus::InProgress],
            'to' => RequestStatus::CompletionSubmitted,
        ],
        // Customer
        'confirm' => [
            'actor' => 'customer',
            'from' => [RequestStatus::InProgress, RequestStatus::CompletionSubmitted],
            'to' => RequestStatus::Completed,
        ],
        'cancel' => [
            'actor' => 'customer',
            'from' => [RequestStatus::Held, RequestStatus::Submitted, RequestStatus::Accepted],
            'to' => RequestStatus::Cancelled,
        ],
    ];

    public function __construct(private readonly ContentGuard $guard) {}

    /**
     * @param  key-of<self::RULES>  $action
     */
    public function handle(User $actor, ServiceRequest $serviceRequest, string $action, int $version, ?string $note = null): ServiceRequest
    {
        $rule = self::RULES[$action];
        $note = $note !== null ? (trim($note) ?: null) : null;
        if ($note !== null) {
            $scan = $this->guard->scan($note);
            if ($scan->isBlocked()) {
                throw new ApiException('content_blocked', 422, fields: ['note' => [__('errors.content_blocked')]], data: ['reasons' => $scan->reasons]);
            }
        }

        $changed = DB::transaction(function () use ($actor, $serviceRequest, $action, $rule, $version, $note) {
            $fresh = ServiceRequest::whereKey($serviceRequest->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->roleOf($actor) !== $rule['actor']) {
                throw new ApiException('forbidden', 403);
            }
            // Already done (a double tap, or a retry after a lost response): nothing to change.
            if ($fresh->status === $rule['to']) {
                return null;
            }
            if ($fresh->version !== $version) {
                throw $this->conflict($fresh, 'conflict');
            }
            if (! in_array($fresh->status, $rule['from'], true)) {
                throw $this->conflict($fresh, 'invalid_transition');
            }
            if (in_array($action, ['start', 'complete'], true) && $fresh->accepted_quote_id === null && $fresh->quotes()->exists()) {
                throw $this->conflict($fresh, 'quote_not_accepted');
            }

            $fresh->transition($rule['to'], $rule['actor'], $actor->getKey(), $note, ['action' => $action]);
            $this->sideEffects($fresh, $action);
            $fresh->version++;
            $fresh->save();

            return $fresh;
        });

        if ($changed === null) {
            return $serviceRequest->fresh();
        }

        ServiceRequestUpdated::dispatch($changed);

        return $changed;
    }

    private function sideEffects(ServiceRequest $serviceRequest, string $action): void
    {
        switch ($action) {
            case 'accept':
                $serviceRequest->accepted_at = now();
                break;
            case 'start':
                $serviceRequest->started_at ??= now();
                break;
            case 'complete':
                $serviceRequest->started_at ??= now();
                break;
            case 'confirm':
                $serviceRequest->completed_at = now();
                break;
            case 'decline':
            case 'cancel':
                $serviceRequest->cancelled_at = now();
                $serviceRequest->quotes()
                    ->where('status', QuoteStatus::Sent)
                    ->update([
                        'status' => QuoteStatus::Rejected->value,
                        'rejected_at' => now(),
                        'updated_at' => now(),
                    ]);
                break;
        }
    }

    private function conflict(ServiceRequest $fresh, string $code): ApiException
    {
        $fresh->load([...ServiceRequestResource::WITH, 'events']);

        return new ApiException($code, 409, data: [
            'data' => ServiceRequestResource::make($fresh)->resolve(request() ?? Request::capture()),
        ]);
    }
}
