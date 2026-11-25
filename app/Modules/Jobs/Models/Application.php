<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Enums\ApplicationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\URL;

/**
 * A seeker's application to a published job vacancy (JOB03, JOB04, AT11, AT13).
 *
 * One application per seeker per vacancy; withdrawal is final. The submitted CV
 * metadata and storage path are snapshotted in `cv_snapshot` and served only to
 * the applicant and the vacancy's employer via a short-lived signed URL.
 */
class Application extends Model
{
    use HasUlids;

    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'applied',
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'status' => ApplicationStatus::class,
            'moderation_flags' => 'array',
            'profile_snapshot' => 'array',
            'cv_snapshot' => 'array',
            'version' => 'integer',
            'client_created_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'shortlisted_at' => 'datetime',
            'decided_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Vacancy, $this>
     */
    public function vacancy(): BelongsTo
    {
        return $this->belongsTo(Vacancy::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function employer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employer_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applicant_id');
    }

    /**
     * @return BelongsTo<Cv, $this>
     */
    public function cv(): BelongsTo
    {
        return $this->belongsTo(Cv::class);
    }

    /**
     * @return HasMany<ApplicationEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ApplicationEvent::class)->orderBy('id');
    }

    /**
     * Applications this user may see: everything they applied for, and everything
     * submitted to their vacancies once it has passed moderation (`held` stays
     * private to the applicant until reviewed).
     *
     * @param  Builder<Application>  $query
     */
    public function scopeFor(Builder $query, User $user): void
    {
        $id = $user->getKey();
        $query->where(fn (Builder $q) => $q->where('applicant_id', $id)
            ->orWhere(fn (Builder $e) => $e->where('employer_id', $id)
                ->whereNotIn('status', ApplicationStatus::hiddenFromEmployer())));
    }

    /** @return 'applicant'|'employer'|null */
    public function roleOf(User $user): ?string
    {
        return match ($user->getKey()) {
            $this->applicant_id => 'applicant',
            $this->employer_id => 'employer',
            default => null,
        };
    }

    /**
     * Short-lived relative-signed link to stream the submitted CV (AT13, DEC18).
     */
    public function signedCvUrl(): string
    {
        return URL::temporarySignedRoute(
            'applications.cv',
            now()->addMinutes(30),
            ['application' => $this->id],
            absolute: false,
        );
    }

    /**
     * Sets a new status and logs an event. Caller holds the row lock, bumps `version` and saves.
     *
     * @param  'applicant'|'employer'|'admin'|'system'  $actorType
     * @param  array<string, mixed>  $data
     */
    public function transition(ApplicationStatus $to, string $actorType, ?string $actorId = null, ?string $reason = null, array $data = []): void
    {
        $from = $this->status;
        $this->status = $to;

        $this->logEvent($from?->value, $to->value, $actorType, $actorId, $reason, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function logEvent(?string $from, string $to, string $actorType, ?string $actorId = null, ?string $reason = null, array $data = []): void
    {
        $this->events()->create([
            'from_state' => $from,
            'to_state' => $to,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'reason' => $reason,
            'data' => $data ?: null,
            'created_at' => now(),
        ]);
    }
}
