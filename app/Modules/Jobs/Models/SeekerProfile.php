<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Taxonomy\Models\Location;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A job seeker's profile (JOB02, DEC18).
 *
 * `discoverable` defaults to false: CVs and seeker profiles are private by
 * default, and only employers the seeker applies to can open their CV.
 */
class SeekerProfile extends Model
{
    use HasUlids;

    /**
     * @var list<string>
     */
    protected $guarded = ['id'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'discoverable' => false,
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'location_id' => 'integer',
            'skills' => 'array',
            'experience' => 'array',
            'education' => 'array',
            'discoverable' => 'boolean',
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

    public function hasContentForCv(): bool
    {
        return filled($this->headline)
            || filled($this->bio)
            || ! empty($this->skills)
            || ! empty($this->experience)
            || ! empty($this->education);
    }
}
