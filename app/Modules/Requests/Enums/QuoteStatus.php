<?php

namespace App\Modules\Requests\Enums;

/**
 * Lifecycle of a single quote version on a service request (ORD05).
 *
 * Each quote row is immutable once sent; when the provider revises the price or
 * scope, a new version (`v2`, `v3`…) is created and the previous `sent` version
 * becomes `superseded`.
 */
enum QuoteStatus: string
{
    case Sent = 'sent';
    case Superseded = 'superseded';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
}
