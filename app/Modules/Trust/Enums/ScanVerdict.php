<?php

namespace App\Modules\Trust\Enums;

/**
 * What happens to scanned text (SAF02, SAF05): clear evasion is blocked with a
 * reason; uncertain cases go to human review rather than automatic punishment.
 */
enum ScanVerdict: string
{
    case Allow = 'allow';
    case Hold = 'hold';
    case Block = 'block';
}
