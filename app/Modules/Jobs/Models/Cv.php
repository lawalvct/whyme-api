<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Enums\CvSource;
use App\Modules\Media\Models\Upload;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

/**
 * A job seeker's CV (JOB02, DEC18, AT13).
 *
 * Stored on the private media disk (`media_private`), either uploaded as a
 * PDF/DOCX that passed ContentGuard text screening or generated as a PDF from
 * the seeker's profile fields with contact details removed.
 */
class Cv extends Model
{
    use HasUlids;

    public const MAX_PER_USER = 5;

    /**
     * @var list<string>
     */
    protected $guarded = ['id'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'locale' => 'en',
        'is_default' => false,
    ];

    protected function casts(): array
    {
        return [
            'source' => CvSource::class,
            'size_bytes' => 'integer',
            'is_default' => 'boolean',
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
     * @return BelongsTo<Upload, $this>
     */
    public function upload(): BelongsTo
    {
        return $this->belongsTo(Upload::class);
    }

    public function extension(): string
    {
        if (str_contains($this->mime, 'pdf') || str_ends_with(strtolower($this->storage_path), '.pdf')) {
            return 'pdf';
        }

        return 'docx';
    }

    /**
     * Short-lived relative-signed link to stream the private CV file (AT13).
     */
    public function signedFileUrl(int $minutes = 30): string
    {
        $path = URL::temporarySignedRoute(
            'cvs.file',
            now()->addMinutes($minutes),
            ['cv' => $this->getKey()],
            absolute: false,
        );

        return url($path);
    }
}
