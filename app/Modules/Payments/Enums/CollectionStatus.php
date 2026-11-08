<?php

namespace App\Modules\Payments\Enums;

/**
 * What a gateway says about a transaction when we ask it (verifyCollection).
 */
enum CollectionStatus: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    /** In progress at the gateway or bank. */
    case Pending = 'pending';
    /** The checkout page was opened (or not) but nothing was paid. */
    case Abandoned = 'abandoned';
    case Reversed = 'reversed';
    case NotFound = 'not_found';
}
