<?php

namespace App\Modules\Requests\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Requests\Enums\QuoteStatus;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Events\ServiceRequestUpdated;
use App\Modules\Requests\Http\Resources\ServiceRequestResource;
use App\Modules\Requests\Models\Quote;
use App\Modules\Requests\Models\ServiceRequest;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Customer declines a specific quote version (e.g. to ask the provider for a lower
 * price, ORD05). The request remains open so the provider can send a revised quote.
 */
class DeclineServiceQuote
{
    public function __construct(private readonly ContentGuard $guard) {}

    public function handle(User $actor, ServiceRequest $serviceRequest, string $quoteId, int $version, ?string $note = null): ServiceRequest
    {
        $note = $note !== null ? (trim($note) ?: null) : null;
        if ($note !== null) {
            $scan = $this->guard->scan($note);
            if ($scan->isBlocked()) {
                throw new ApiException(
                    'content_blocked',
                    422,
                    fields: ['note' => [__('errors.content_blocked')]],
                    data: ['reasons' => $scan->reasons],
                );
            }
        }

        $changed = DB::transaction(function () use ($actor, $serviceRequest, $quoteId, $version, $note) {
            $fresh = ServiceRequest::whereKey($serviceRequest->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->roleOf($actor) !== 'customer') {
                throw new ApiException('forbidden', 403);
            }

            /** @var Quote|null $quote */
            $quote = $fresh->quotes()->whereKey($quoteId)->lockForUpdate()->first();
            if ($quote === null) {
                throw new ApiException('not_found', 404);
            }

            if ($quote->status === QuoteStatus::Rejected) {
                return null;
            }
            if ($fresh->version !== $version) {
                throw $this->conflict($fresh, 'conflict');
            }
            if (! in_array($fresh->status, [RequestStatus::Submitted, RequestStatus::Accepted], true) || $quote->status !== QuoteStatus::Sent) {
                throw $this->conflict($fresh, 'invalid_transition');
            }

            $quote->status = QuoteStatus::Rejected;
            $quote->rejected_at = now();
            $quote->rejection_note = $note;
            $quote->save();

            $fresh->logEvent(
                $fresh->status->value,
                'quote_declined',
                'customer',
                $actor->getKey(),
                $note,
                [
                    'quote_id' => $quote->getKey(),
                    'quote_version' => $quote->version,
                    'amount_kobo' => $quote->amount_kobo,
                ],
            );

            $fresh->version++;
            $fresh->save();

            return $fresh;
        });

        if ($changed === null) {
            return $serviceRequest->fresh();
        }

        ServiceRequestUpdated::dispatch($changed);

        return $changed;
    }

    private function conflict(ServiceRequest $fresh, string $code): ApiException
    {
        $fresh->load([...ServiceRequestResource::WITH, 'events']);

        return new ApiException($code, 409, data: [
            'data' => ServiceRequestResource::make($fresh)->resolve(request() ?? Request::capture()),
        ]);
    }
}
