<?php

namespace App\Modules\Disputes\Actions;

use App\Modules\Disputes\Enums\DisputeCategory;
use App\Modules\Disputes\Enums\DisputeState;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Actions\ApplyDisputeToOrder;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Report a problem" (DSP02, DSP03): the buyer says what's wrong, the order's money is held
 * at once, and staff take it from there. One active report per order: a second tap returns
 * the one already open.
 */
class OpenDispute
{
    public function __construct(
        private readonly ApplyDisputeToOrder $orders,
        private readonly ContentGuard $guard,
    ) {}

    public function handle(User $buyer, Order $order, DisputeCategory $category, string $description, ?int $amountKobo): Dispute
    {
        if ($existing = Dispute::active()->where('order_id', $order->getKey())->first()) {
            return $existing;
        }

        $description = trim($description);
        $scan = $this->guard->scan($description);
        if ($scan->isBlocked()) {
            throw new ApiException('content_blocked', 422, fields: ['description' => [__('errors.content_blocked')]], data: ['reasons' => $scan->reasons]);
        }
        if ($amountKobo !== null && ($amountKobo < 1 || $amountKobo > $order->total_kobo)) {
            throw ApiException::field('dispute_amount_invalid', 'amount_kobo');
        }

        try {
            $dispute = DB::transaction(function () use ($buyer, $order, $category, $description, $amountKobo) {
                $id = (string) Str::ulid();
                $locked = $this->orders->hold($order, $buyer, $id);

                $dispute = new Dispute;
                $dispute->forceFill([
                    'id' => $id,
                    'order_id' => $locked->getKey(),
                    'opened_by' => $buyer->getKey(),
                    'category' => $category,
                    'description' => $description,
                    'amount_kobo' => $amountKobo ?? $locked->total_kobo,
                    'active_order_id' => $locked->getKey(),
                ])->save();
                $dispute->events()->create([
                    'to_state' => DisputeState::Open->value, 'actor_type' => 'buyer', 'actor_id' => $buyer->getKey(),
                    'data' => ['category' => $category->value], 'created_at' => now(),
                ]);

                return $dispute;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Opened twice at once: the other request won.
            return Dispute::active()->where('order_id', $order->getKey())->first() ?? throw $e;
        }

        OrderUpdated::dispatch($order->fresh());

        return $dispute;
    }
}
