<?php

namespace App\Modules\Taxonomy\Enums;

enum CategoryType: string
{
    case Product = 'product';
    case Service = 'service';
    case Job = 'job';
}
