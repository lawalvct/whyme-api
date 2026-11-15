<?php

namespace App\Modules\Requests\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Actions\PlaceServiceOrder;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Requests\Enums\QuoteStatus;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Events\ServiceRequestUpdated;
use App\Modules\Requests\Http\Resources\ServiceRequestResource;
use App\Modules\Requests\Models\Quote;
use App\Modules\Requests\Models\ServiceRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Customer accepts a specific quote version on a service request (ORD05).
 *
 * Snapshots the agreed amount and scope onto the service request without creating
 * a payment (paying for services is deferred to Phase 3). If the provider sent a
 * newer quote version meanwhile, accepting the older `superseded` quote is refused
 * with `409 quote_superseded` and the latest request payload.
 */
class AcceptServiceQuote
{
    public function __construct(private readonly PlaceServiceOrder $placeServiceOrder) {}

    public function handle(User $actor, ServiceRequest $serviceRequest, string $quoteId, int $version): ServiceRequest
    {
        $changed = DB::transaction(function () use ($actor, $serviceRequest, $quoteId, $version) {
            $fresh = ServiceRequest::whereKey($serviceRequest->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->roleOf($actor) !== 'customer') {
                throw new ApiException('forbidden', 403);
            }

            /** @var Quote|null $quote */
            $quote = $fresh->quotes()->whereKey($quoteId)->lockForUpdate()->first();
            if ($quote === null) {
                throw new ApiException('not_found', 404);
            }

            // Idempotent repeat: the customer already accepted this exact quote.
            if ($fresh->accepted_quote_id === $quote->getKey() && $quote->status === QuoteStatus::Accepted) {
                return null;
            }

            if ($quote->status === QuoteStatus::Superseded) {
                throw $this->conflict($fresh, 'quote_superseded');
            }
            if ($fresh->accepted_quote_id !== null) {
                throw $this->conflict($fresh, 'quote_already_accepted');
            }
            if ($fresh->version !== $version) {
                throw $this->conflict($fresh, 'conflict');
            }
            if (! in_array($fresh->status, [RequestStatus::Submitted, RequestStatus::Accepted], true) || $quote->status !== QuoteStatus::Sent) {
                throw $this->conflict($fresh, 'invalid_transition');
            }

            $quote->status = QuoteStatus::Accepted;
            $quote->accepted_at = now();
            $quote->save();

            if ($fresh->status === RequestStatus::Submitted) {
                $fresh->transition(RequestStatus::Accepted, 'provider', $fresh->provider_id, null, ['action' => 'accept']);
                $fresh->accepted_at ??= now();
            }

            $fresh->accepted_quote_id = $quote->getKey();
            $fresh->agreed_amount_kobo = $quote->amount_kobo;
            $fresh->agreed_scope = $quote->scope;
            $fresh->quote_accepted_at = now();

            $order = $this->placeServiceOrder->createOnQuoteAccepted($fresh, $quote);

            $fresh->logEvent(
                $fresh->status->value,
                'quote_accepted',
                'customer',
                $actor->getKey(),
                null,
                array_filter([
                    'quote_id' => $quote->getKey(),
                    'quote_version' => $quote->version,
                    'amount_kobo' => $quote->amount_kobo,
                    'order_id' => $order?->getKey(),
                    'order_number' => $order?->number,
                ], fn ($v) => $v !== null),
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
