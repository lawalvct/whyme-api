<?php

namespace App\Modules\Disputes\Http\Controllers;

use App\Modules\Disputes\Actions\AddStatement;
use App\Modules\Disputes\Actions\OpenDispute;
use App\Modules\Disputes\Actions\WithdrawDispute;
use App\Modules\Disputes\Enums\DisputeCategory;
use App\Modules\Disputes\Http\Requests\DisputeStatementRequest;
use App\Modules\Disputes\Http\Requests\OpenDisputeRequest;
use App\Modules\Disputes\Http\Requests\WithdrawDisputeRequest;
use App\Modules\Disputes\Http\Resources\DisputeResource;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Report a problem" on a paid order (DSP02–DSP04). Only the order's buyer and seller
 * can see a dispute; anyone else gets a 404.
 */
class DisputeController
{
    /**
     * Buyer: report a problem. The order's money is held until WHY ME resolves it, and the
     * order can't be confirmed meanwhile. If a report is already open, that one comes back.
     */
    public function store(OpenDisputeRequest $request, string $order, OpenDispute $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $found = Order::for($user)->findOrFail($order);
        $dispute = $action->handle(
            $user,
            $found,
            DisputeCategory::from($request->validated('category')),
            (string) $request->validated('description'),
            $request->validated('amount_kobo') !== null ? (int) $request->validated('amount_kobo') : null,
        );

        return DisputeResource::make($this->load($dispute))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $dispute): DisputeResource
    {
        return DisputeResource::make($this->find($request->user(), $dispute));
    }

    /**
     * Buyer or seller: add to the story. Staff replies appear here too, as "WHY ME".
     */
    public function statement(DisputeStatementRequest $request, string $dispute, AddStatement $action): JsonResponse
    {
        $found = $this->find($request->user(), $dispute);
        $action->handle($request->user(), $found, (string) $request->validated('body'));

        return DisputeResource::make($this->load($found->fresh()))->response()->setStatusCode(201);
    }

    /**
     * Buyer: the problem is sorted. Money the buyer had confirmed becomes eligible for release again.
     */
    public function withdraw(WithdrawDisputeRequest $request, string $dispute, WithdrawDispute $action): DisputeResource
    {
        $found = $this->find($request->user(), $dispute);

        return DisputeResource::make($this->load($action->handle($request->user(), $found, (int) $request->validated('version'))));
    }

    private function find(User $user, string $id): Dispute
    {
        $dispute = $this->load(Dispute::findOrFail($id));
        abort_if($dispute->order->roleOf($user) === null, 404);

        return $dispute;
    }

    private function load(Dispute $dispute): Dispute
    {
        return $dispute->load(['order', 'statements']);
    }
}
