<?php

namespace App\Modules\Payments\Exceptions;

use RuntimeException;

/**
 * A webhook without a valid signature (or too old to trust). Answered with 401.
 */
class InvalidWebhook extends RuntimeException {}
