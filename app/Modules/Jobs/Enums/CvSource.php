<?php

namespace App\Modules\Jobs\Enums;

enum CvSource: string
{
    case Uploaded = 'uploaded';
    case Generated = 'generated';
}
