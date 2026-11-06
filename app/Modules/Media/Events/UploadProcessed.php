<?php

namespace App\Modules\Media\Events;

use App\Modules\Media\Models\Upload;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An upload finished processing: it is now ready, or it was rejected. Modules
 * that attach uploads (listings now; verification and chat later) react to it.
 */
class UploadProcessed
{
    use Dispatchable;

    public function __construct(public readonly Upload $upload) {}
}
