<?php

namespace App\Modules\Media\Enums;

enum UploadStatus: string
{
    case Processing = 'processing';
    case Ready = 'ready';
    case Rejected = 'rejected';
}
