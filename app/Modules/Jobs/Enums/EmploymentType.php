<?php

namespace App\Modules\Jobs\Enums;

/**
 * The six employment types in JOB01.
 */
enum EmploymentType: string
{
    case FullTime = 'full_time';
    case PartTime = 'part_time';
    case Temporary = 'temporary';
    case Internship = 'internship';
    case Apprenticeship = 'apprenticeship';
    case Contract = 'contract';
}
