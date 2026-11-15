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
 * Provider sends or revises a price quote on a service request (ORD05).
 *
 * Each quote version (`v1`, `v2`…) is immutable once sent; sending a new version
 * marks any earlier `sent` version as `superseded`. If the request is still
 * `submitted`, sending a quote also accepts the request so the customer can see
 * that the provider is ready to take on the work at that price.
 */
class SendServiceQuote
{
    public function __construct(private readonly ContentGuard $guard) {}

    /**
     * @param  array{version: int, amount_kobo: int, scope: string, estimated_days?: int|null}  $input
     */
    public function handle(User $actor, ServiceRequest $serviceRequest, array $input): ServiceRequest
    {
        $scope = trim($input['scope']);
        $scan = $this->guard->scan($scope);
        if ($scan->isBlocked()) {
            throw new ApiException(
                'content_blocked',
                422,
                fields: ['scope' => [__('errors.content_blocked')]],
                data: ['reasons' => $scan->reasons],
            );
        }

        $changed = DB::transaction(function () use ($actor, $serviceRequest, $input, $scope) {
            $fresh = ServiceRequest::whereKey($serviceRequest->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->roleOf($actor) !== 'provider') {
                throw new ApiException('forbidden', 403);
            }
            if ($fresh->accepted_quote_id !== null) {
                throw $this->conflict($fresh, 'quote_already_accepted');
            }
            if (! in_array($fresh->status, [RequestStatus::Submitted, RequestStatus::Accepted], true)) {
                throw $this->conflict($fresh, 'invalid_transition');
            }
            if ($fresh->version !== (int) $input['version']) {
                throw $this->conflict($fresh, 'conflict');
            }

            $fresh->quotes()
                ->where('status', QuoteStatus::Sent)
                ->update([
                    'status' => QuoteStatus::Superseded->value,
                    'superseded_at' => now(),
                    'updated_at' => now(),
                ]);

            $nextVersion = ((int) $fresh->quotes()->max('version')) + 1;

            $quote = new Quote;
            $quote->service_request_id = $fresh->getKey();
            $quote->provider_id = $actor->getKey();
            $quote->version = $nextVersion;
            $quote->amount_kobo = (int) $input['amount_kobo'];
            $quote->currency = $fresh->currency;
            $quote->scope = $scope;
            $quote->estimated_days = isset($input['estimated_days']) ? (int) $input['estimated_days'] : null;
            $quote->status = QuoteStatus::Sent;
            $quote->sent_at = now();
            $quote->save();

            if ($fresh->status === RequestStatus::Submitted) {
                $fresh->transition(RequestStatus::Accepted, 'provider', $actor->getKey(), null, ['action' => 'accept']);
                $fresh->accepted_at ??= now();
            }

            $fresh->logEvent(
                $fresh->status->value,
                'quote_sent',
                'provider',
                $actor->getKey(),
                $scope,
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
