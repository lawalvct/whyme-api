<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Contracts\CollectsPayments;
use App\Modules\Payments\Contracts\TracksRefunds;
use LogicException;

/**
 * Which module handles a verified payment, and a refund, for each payable type.
 * Modules register themselves (the Orders module registers 'order'), so Payments never
 * reaches into them.
 */
class Payables
{
    /** @var array<string, class-string<CollectsPayments>> */
    private array $handlers = [];

    /** @var array<string, class-string<TracksRefunds>> */
    private array $refundHandlers = [];

    /**
     * @param  class-string<CollectsPayments>  $handler
     */
    public function register(string $type, string $handler): void
    {
        $this->handlers[$type] = $handler;
    }

    /**
     * @param  class-string<TracksRefunds>  $handler
     */
    public function registerRefunds(string $type, string $handler): void
    {
        $this->refundHandlers[$type] = $handler;
    }

    public function handler(string $type): CollectsPayments
    {
        $class = $this->handlers[$type] ?? throw new LogicException("No payment handler for '$type'.");

        return app($class);
    }

    public function refundHandler(string $type): TracksRefunds
    {
        $class = $this->refundHandlers[$type] ?? throw new LogicException("No refund handler for '$type'.");

        return app($class);
    }
}
