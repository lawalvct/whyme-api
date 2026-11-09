<?php

namespace App\Modules\Payments\Exceptions;

use RuntimeException;

/**
 * The gateway answered and said no (e.g. a refund larger than what's left on the
 * transaction). Unlike GatewayUnavailable, asking again won't change the answer.
 */
class GatewayRejected extends RuntimeException {}
