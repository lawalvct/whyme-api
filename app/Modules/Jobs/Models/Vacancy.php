<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Catalogue\Models\Concerns\HasSlug;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\VerificationState;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Jobs\Enums\EmploymentType;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Platform\Support\SearchText;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A job vacancy posted by an employer (JOB01, JOB05, JOB06).
 * Contact details never live here: seekers apply in-app through WHY ME (COM01).
 */
#[Fillable([
    'client_id', 'employer_id', 'category_id', 'location_id', 'title', 'company_name',
    'employment_type', 'description', 'requirements', 'experience',
    'salary_min_kobo', 'salary_max_kobo', 'currency', 'deadline_at', 'application_method',
    'is_featured', 'featured_until',
])]
class Vacancy extends Model
{
    use HasSlug, HasUlids, SoftDeletes;

    protected function slugSource(): string
    {
        return 'title';
    }

    protected static function slugType(): string
    {
        return 'vacancy';
    }

    protected static function slugFallback(): string
    {
        return 'job';
    }

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'currency' => 'NGN',
        'application_method' => 'in_app',
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'employment_type' => EmploymentType::class,
            'status' => VacancyStatus::class,
            'salary_min_kobo' => 'integer',
            'salary_max_kobo' => 'integer',
            'deadline_at' => 'datetime',
            'is_featured' => 'boolean',
            'moderation_flags' => 'array',
            'version' => 'integer',
            'submitted_at' => 'datetime',
            'published_at' => 'datetime',
            'featured_until' => 'datetime',
            'expires_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function isFeatured(): bool
    {
        return (bool) $this->is_featured
            && $this->status === VacancyStatus::Published
            && ! $this->trashed()
            && ($this->featured_until === null || $this->featured_until->isFuture());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function employer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employer_id');
    }

    /**
     * @return HasOne<EmployerProfile, $this>
     */
    public function employerProfile(): HasOne
    {
        return $this->hasOne(EmployerProfile::class, 'user_id', 'employer_id');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return HasOne<JobEntitlement, $this>
     */
    public function entitlement(): HasOne
    {
        return $this->hasOne(JobEntitlement::class);
    }

    /**
     * @return HasMany<Application, $this>
     */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class)->orderByDesc('id');
    }

    public function employerIsVerified(): bool
    {
        return $this->employer?->capabilities->contains(
            fn (UserCapability $c) => $c->capability === Capability::Employer && $c->verification_state === VerificationState::Verified,
        ) ?? false;
    }

    /**
     * Whether seekers can currently submit an application to this vacancy (JOB04, JOB06).
     */
    public function isOpenForApplications(): bool
    {
        return $this->status === VacancyStatus::Published
            && ! $this->trashed()
            && $this->deadline_at !== null
            && $this->deadline_at->isFuture()
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /**
     * @param  Builder<Vacancy>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', VacancyStatus::Published);
    }

    /**
     * Active vacancies shown in public browse and search (JOB06: expired or past-deadline
     * jobs disappear from active discovery).
     *
     * @param  Builder<Vacancy>  $query
     */
    public function scopeOpenForDiscovery(Builder $query): void
    {
        $query->where('status', VacancyStatus::Published)
            ->where('deadline_at', '>', now())
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * @param  Builder<Vacancy>  $query
     * @param  array{category_id?: int|null, location_ids?: list<int>|null, employment_type?: string|null, min_salary?: int|null}  $filters
     */
    public function scopeMatching(Builder $query, array $filters): void
    {
        $query
            ->when($filters['category_id'] ?? null, fn ($q, $v) => $q->where('category_id', $v))
            ->when(($filters['location_ids'] ?? null) !== null, fn ($q) => $q->whereIn('location_id', $filters['location_ids']))
            ->when($filters['employment_type'] ?? null, fn ($q, $v) => $q->where('employment_type', $v))
            ->when(($filters['min_salary'] ?? null) !== null, fn ($q) => $q->where(
                fn (Builder $s) => $s->where('salary_max_kobo', '>=', $filters['min_salary'])
                    ->orWhere(fn (Builder $s2) => $s2->whereNull('salary_max_kobo')->where('salary_min_kobo', '>=', $filters['min_salary'])),
            ));
    }

    public function refreshSearchText(): void
    {
        $this->unsetRelation('category');
        $this->unsetRelation('location');
        $names = array_values(array_filter($this->category->name ?? []));

        $this->search_text = SearchText::from(
            $this->title,
            $this->company_name,
            $this->description,
            $this->requirements,
            $this->experience,
            ...[...$names, $this->location?->name],
        );
    }
}
