<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Catalogue\Models\Concerns\HasSlug;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\VerificationState;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Taxonomy\Models\Location;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An employer's company details used when posting jobs (JOB01, ACC07).
 * One per user. Contact details stay private: applicants apply in-app (COM01).
 */
#[Fillable(['user_id', 'company_name', 'location_id', 'about'])]
class EmployerProfile extends Model
{
    use HasSlug, HasUlids;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'version' => 1,
    ];

    protected function slugSource(): string
    {
        return 'company_name';
    }

    protected static function slugType(): string
    {
        return 'employer';
    }

    protected static function slugFallback(): string
    {
        return 'employer';
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function isVerified(): bool
    {
        return $this->user?->capabilities->contains(
            fn (UserCapability $c) => $c->capability === Capability::Employer && $c->verification_state === VerificationState::Verified,
        ) ?? false;
    }
}
