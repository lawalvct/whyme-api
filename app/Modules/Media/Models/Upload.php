<?php

namespace App\Modules\Media\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Media\Enums\UploadPurpose;
use App\Modules\Media\Enums\UploadStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A file a user sent us. It stays on the private disk; only the sizes of photos
 * on published listings are ever copied to the public disk (docs/01 §6.5).
 *
 * Retention: an upload that was never attached to anything (or was detached) is
 * deleted with its files after `RETENTION_DAYS`.
 */
class Upload extends Model
{
    use HasUlids, Prunable;

    public const RETENTION_DAYS = 7;

    public const DISK = 'media_private';

    /**
     * @var list<string>
     */
    protected $guarded = ['id'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'processing',
    ];

    protected function casts(): array
    {
        return [
            'purpose' => UploadPurpose::class,
            'status' => UploadStatus::class,
            'variants' => 'array',
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'approved_at' => 'datetime',
            'attached_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function isReady(): bool
    {
        return $this->status === UploadStatus::Ready;
    }

    /**
     * Ready and seen by a moderator: the only state in which a copy may be public.
     */
    public function isPublishable(): bool
    {
        return $this->isReady() && $this->approved_at !== null;
    }

    /**
     * Where this upload's files live on the private disk.
     */
    public function directory(): string
    {
        return "uploads/{$this->owner_id}/{$this->id}";
    }

    public function variantPath(string $variant): ?string
    {
        return $this->variants[$variant] ?? null;
    }

    /**
     * Deletes every file this upload has on the private disk.
     */
    public function deleteFiles(): void
    {
        Storage::disk(self::DISK)->deleteDirectory($this->directory());
    }

    /**
     * @return Builder<Upload>
     */
    public function prunable(): Builder
    {
        return static::whereNull('attached_at')
            ->where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }

    protected function pruning(): void
    {
        $this->deleteFiles();
    }
}
