<?php

namespace App\Modules\Messaging\Enums;

/**
 * sent: both sides see it. held: only the sender sees it, a moderator decides.
 * rejected: a moderator refused it; only the sender sees it, with the reason.
 */
enum MessageStatus: string
{
    case Sent = 'sent';
    case Held = 'held';
    case Rejected = 'rejected';
}
