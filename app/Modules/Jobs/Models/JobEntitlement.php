<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tracks an employer's job-posting entitlements (JOB05, JOB06, AT12).
 *
 * The first standard job is free for 30 days (`free_first`) and is consumed only
 * when a vacancy is first published (never on draft creation). The row is kept
 * permanently (`vacancy_id` is nullable on delete) so deleting and reposting a
 * job cannot reset free-first-job eligibility.
 */
#[Fillable(['employer_id', 'kind', 'vacancy_id', 'billing_purchase_id', 'term_days', 'consumed_at', 'expires_at', 'free_first_employer_id'])]
class JobEntitlement extends Model
{
    use HasUlids;

    public const KIND_FREE_FIRST = 'free_first';

    public const KIND_STANDARD = 'standard';

    public const KIND_FEATURED = 'featured';

    protected static function booted(): void
    {
        static::saving(function (self $entitlement): void {
            $entitlement->free_first_employer_id = $entitlement->kind === self::KIND_FREE_FIRST
                ? $entitlement->employer_id
                : null;
        });
    }

    protected function casts(): array
    {
        return [
            'term_days' => 'integer',
            'consumed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function employer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employer_id');
    }

    /**
     * @return BelongsTo<Vacancy, $this>
     */
    public function vacancy(): BelongsTo
    {
        return $this->belongsTo(Vacancy::class);
    }
}
