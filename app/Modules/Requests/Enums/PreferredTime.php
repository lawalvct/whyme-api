<?php

namespace App\Modules\Requests\Enums;

enum PreferredTime: string
{
    case Morning = 'morning';
    case Afternoon = 'afternoon';
    case Evening = 'evening';
    case Any = 'any';
}
