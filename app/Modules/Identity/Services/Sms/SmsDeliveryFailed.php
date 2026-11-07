<?php

namespace App\Modules\Identity\Services\Sms;

use RuntimeException;

/**
 * The provider didn't accept the message: unreachable, out of credit, sender ID
 * not approved, and so on. The message (never the SMS text) is safe to log.
 */
class SmsDeliveryFailed extends RuntimeException {}
