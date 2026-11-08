<?php

namespace App\Modules\Payments\Exceptions;

use RuntimeException;

/**
 * The gateway couldn't be reached, timed out, or refused the call. Nothing is
 * assumed about the payment: it stays open and reconciliation asks again.
 */
class GatewayUnavailable extends RuntimeException {}
