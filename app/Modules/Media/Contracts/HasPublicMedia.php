<?php

namespace App\Modules\Media\Contracts;

/**
 * Something uploads can be attached to (a listing, a profile), whose approved
 * images are copied to the public disk while it is publicly visible.
 * Implemented by Eloquent models that use InteractsWithMedia and have a
 * morph-map alias (CatalogueServiceProvider).
 */
interface HasPublicMedia
{
    /**
     * The user whose uploads may be attached.
     */
    public function mediaOwnerId(): string;

    /**
     * Whether its approved images may be on the public disk right now.
     */
    public function mediaIsPublic(): bool;
}
