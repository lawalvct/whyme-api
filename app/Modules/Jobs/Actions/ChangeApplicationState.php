<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Enums\ApplicationStatus;
use App\Modules\Jobs\Http\Resources\ApplicationResource;
use App\Modules\Jobs\Models\Application;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Employer and applicant steps on a job application (JOB03, PRD §5).
 *
 * Each step locks the row, checks the actor, checks the version the person was
 * looking at, and logs an event. Repeating an action that already took place
 * changes nothing and returns the current application (STA01).
 *
 * Withdrawal by the applicant is final for that vacancy.
 */
class ChangeApplicationState
{
    /**
     * @var array<string, array{actor: 'applicant'|'employer', from: list<ApplicationStatus>, to: ApplicationStatus}>
     */
    private const RULES = [
        'review' => [
            'actor' => 'employer',
            'from' => [ApplicationStatus::Applied],
            'to' => ApplicationStatus::Reviewing,
        ],
        'shortlist' => [
            'actor' => 'employer',
            'from' => [ApplicationStatus::Applied, ApplicationStatus::Reviewing],
            'to' => ApplicationStatus::Shortlisted,
        ],
        'accept' => [
            'actor' => 'employer',
            'from' => [ApplicationStatus::Applied, ApplicationStatus::Reviewing, ApplicationStatus::Shortlisted],
            'to' => ApplicationStatus::Accepted,
        ],
        'reject' => [
            'actor' => 'employer',
            'from' => [ApplicationStatus::Applied, ApplicationStatus::Reviewing, ApplicationStatus::Shortlisted],
            'to' => ApplicationStatus::Rejected,
        ],
        'withdraw' => [
            'actor' => 'applicant',
            'from' => [
                ApplicationStatus::Held,
                ApplicationStatus::Applied,
                ApplicationStatus::Reviewing,
                ApplicationStatus::Shortlisted,
            ],
            'to' => ApplicationStatus::Withdrawn,
        ],
    ];

    public function __construct(private readonly ContentGuard $guard) {}

    /**
     * @param  key-of<self::RULES>  $action
     */
    public function handle(User $actor, Application $application, string $action, int $version, ?string $note = null): Application
    {
        $rule = self::RULES[$action];
        $note = $note !== null ? (trim($note) ?: null) : null;

        if ($note !== null) {
            $scan = $this->guard->scan($note);
            if ($scan->isBlocked()) {
                throw new ApiException(
                    'content_blocked',
                    422,
                    fields: ['note' => [__('errors.content_blocked')]],
                    data: ['reasons' => $scan->reasons],
                );
            }
        }

        $changed = DB::transaction(function () use ($actor, $application, $action, $rule, $version, $note) {
            $fresh = Application::whereKey($application->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->roleOf($actor) !== $rule['actor']) {
                throw new ApiException('forbidden', 403);
            }

            if ($fresh->status === $rule['to']) {
                return null;
            }

            if ($fresh->version !== $version) {
                throw $this->conflict($fresh, 'conflict');
            }

            if (! in_array($fresh->status, $rule['from'], true)) {
                throw $this->conflict($fresh, 'invalid_transition');
            }

            $fresh->transition($rule['to'], $rule['actor'], $actor->getKey(), $note, ['action' => $action]);
            $this->sideEffects($fresh, $action, $note);
            $fresh->version++;
            $fresh->save();

            return $fresh;
        });

        if ($changed === null) {
            return $application->fresh();
        }

        return $changed;
    }

    private function sideEffects(Application $application, string $action, ?string $note): void
    {
        if ($note !== null) {
            $application->status_note = $note;
        }

        switch ($action) {
            case 'review':
                $application->reviewed_at ??= now();
                break;
            case 'shortlist':
                $application->reviewed_at ??= now();
                $application->shortlisted_at ??= now();
                break;
            case 'accept':
            case 'reject':
                $application->reviewed_at ??= now();
                $application->decided_at = now();
                break;
            case 'withdraw':
                $application->withdrawn_at = now();
                break;
        }
    }

    private function conflict(Application $fresh, string $code): ApiException
    {
        $fresh->load([...ApplicationResource::WITH, 'events']);

        return new ApiException($code, 409, data: [
            'data' => ApplicationResource::make($fresh)->resolve(request() ?? Request::capture()),
        ]);
    }
}
