<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Contracts\CollectsPayments;
use LogicException;

/**
 * Which module handles a verified payment for each payable type. Modules register
 * themselves (the Orders module registers 'order'), so Payments never reaches into them.
 */
class Payables
{
    /** @var array<string, class-string<CollectsPayments>> */
    private array $handlers = [];

    /**
     * @param  class-string<CollectsPayments>  $handler
     */
    public function register(string $type, string $handler): void
    {
        $this->handlers[$type] = $handler;
    }

    public function handler(string $type): CollectsPayments
    {
        $class = $this->handlers[$type] ?? throw new LogicException("No payment handler for '$type'.");

        return app($class);
    }
}
