<?php

namespace App\Modules\Media\Concerns;

use App\Modules\Media\Models\Upload;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Attached uploads, by collection, in display order. Change them through the
 * Gallery service, never by attaching directly: it checks ownership, limits
 * and review state.
 */
trait InteractsWithMedia
{
    /**
     * Every attached upload, in every collection.
     *
     * @return MorphToMany<Upload, $this>
     */
    public function media(): MorphToMany
    {
        return $this->morphToMany(Upload::class, 'attachable', 'media_attachments')
            ->withPivot(['collection', 'position'])
            ->withTimestamps()
            ->orderByPivot('position');
    }

    /**
     * @return MorphToMany<Upload, $this>
     */
    public function photos(): MorphToMany
    {
        return $this->media()->wherePivot('collection', 'photos');
    }
}
