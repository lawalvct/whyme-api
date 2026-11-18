<?php

namespace App\Modules\Requests\Services;

use App\Modules\Identity\Contracts\AccountClosure;
use App\Modules\Identity\Models\User;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\ServiceRequest;
use Illuminate\Database\Eloquent\Builder;

/**
 * Service requests when an account is deleted: any request still open, sent or received,
 * must be finished, cancelled or declined first. Finished ones stay as the record.
 */
class RequestsAccountClosure implements AccountClosure
{
    private const FINISHED = [RequestStatus::Declined, RequestStatus::Completed, RequestStatus::Cancelled, RequestStatus::Rejected];

    public function blockers(User $user): array
    {
        $open = ServiceRequest::where(fn (Builder $q) => $q->where('customer_id', $user->getKey())->orWhere('provider_id', $user->getKey()))
            ->whereNotIn('status', self::FINISHED)
            ->count();

        return $open > 0 ? ['requests_open' => $open] : [];
    }

    public function close(User $user): void {}
}
