<?php

namespace App\Modules\Requests\Actions;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Enums\ProfileKind;
use App\Modules\Catalogue\Enums\ProfileStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Catalogue\Support\PhotoLimits;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Enums\UploadPurpose;
use App\Modules\Media\Services\Gallery;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Requests\Enums\PreferredTime;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Events\ServiceRequestUpdated;
use App\Modules\Requests\Models\ServiceRequest;
use App\Modules\Trust\Enums\ScanVerdict;
use App\Modules\Trust\Services\ContentGuard;
use App\Modules\Trust\Support\ScanResult;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Submits a customer's service request to one provider (REQ01, REQ03, JRN02).
 *
 * Requests prepared offline carry `client_id` and `client_created_at`: a replay
 * returns the same request (AT08), and both the offline creation time and the
 * server submission time are kept (REQ03). If attached photos are still being
 * processed, 425 `photos_processing` (retryable) rolls back so the outbox tries
 * again once the photos are ready (OFF05).
 */
class CreateServiceRequest
{
    private const NUMBER_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(
        private readonly ContentGuard $guard,
        private readonly Gallery $photos,
        private readonly PhotoLimits $limits,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated StoreServiceRequestRequest input
     */
    public function handle(User $customer, array $data): ServiceRequest
    {
        $clientId = $data['client_id'] ?? null;
        if ($clientId !== null && ($existing = $this->existing($customer, (string) $clientId))) {
            return $existing;
        }

        [$provider, $listing, $profile, $defaultCategoryId] = $this->resolveTarget(
            $data['listing_id'] ?? null,
            $data['profile_id'] ?? null,
        );

        if ($provider->getKey() === $customer->getKey()) {
            throw new ApiException('cannot_request_own_service', 422);
        }

        if ($provider->isSuspended()) {
            throw new ApiException('provider_unavailable', 422);
        }

        $title = trim((string) $data['title']);
        $description = trim((string) $data['description']);
        $scan = $this->screenText($title, $description);

        $status = $scan->verdict === ScanVerdict::Hold ? RequestStatus::Held : RequestStatus::Submitted;
        $now = now();
        $clientCreatedAt = ! empty($data['client_created_at']) ? Carbon::parse((string) $data['client_created_at']) : null;

        $serviceRequest = new ServiceRequest;
        $serviceRequest->forceFill([
            'number' => $this->number(),
            'client_id' => $clientId,
            'customer_id' => $customer->getKey(),
            'provider_id' => $provider->getKey(),
            'listing_id' => $listing?->getKey(),
            'profile_id' => $profile?->getKey(),
            'category_id' => (int) ($data['category_id'] ?? $defaultCategoryId),
            'location_id' => (int) $data['location_id'],
            'title' => $title,
            'description' => $description,
            'preferred_date' => $data['preferred_date'] ?? null,
            'preferred_time' => isset($data['preferred_time']) ? PreferredTime::from((string) $data['preferred_time']) : null,
            'budget_min_kobo' => isset($data['budget_min_kobo']) ? (int) $data['budget_min_kobo'] : null,
            'budget_max_kobo' => isset($data['budget_max_kobo']) ? (int) $data['budget_max_kobo'] : null,
            'currency' => 'NGN',
            'status' => $status,
            'moderation_flags' => $scan->verdict === ScanVerdict::Hold ? $scan->reasons : null,
            'version' => 1,
            'client_created_at' => $clientCreatedAt,
            'submitted_at' => $now,
        ]);

        try {
            $created = DB::transaction(function () use ($serviceRequest, $customer, $data) {
                $serviceRequest->save();

                if (! empty($data['photo_ids'])) {
                    $this->photos->replace(
                        $serviceRequest,
                        'photos',
                        $data['photo_ids'],
                        $this->limits->request(),
                        'photo_ids',
                        UploadPurpose::RequestPhoto,
                    );
                    $this->photos->assertSubmittable($serviceRequest, 'photo_ids');
                }

                $serviceRequest->logEvent(null, $serviceRequest->status->value, 'customer', $customer->getKey());

                return $serviceRequest;
            });
        } catch (UniqueConstraintViolationException $e) {
            return ($clientId !== null ? $this->existing($customer, (string) $clientId) : null) ?? throw $e;
        }

        ServiceRequestUpdated::dispatch($created);

        return $created;
    }

    /**
     * @return array{0: User, 1: Listing|null, 2: Profile|null, 3: int}
     */
    private function resolveTarget(?string $listingId, ?string $profileId): array
    {
        if ($listingId !== null) {
            $listing = Listing::with(['seller', 'sellerProfiles'])->find($listingId);
            if ($listing === null || $listing->status !== ListingStatus::Published || $listing->trashed()) {
                throw new ApiException('provider_unavailable', 422);
            }
            if ($listing->kind !== ListingKind::Service) {
                throw new ApiException('request_not_service', 422);
            }

            $providerProfile = $listing->sellerProfile();

            return [$listing->seller, $listing, $providerProfile, (int) $listing->category_id];
        }

        $profile = $profileId !== null ? Profile::with('user')->find($profileId) : null;
        if ($profile === null || $profile->status !== ProfileStatus::Published) {
            throw new ApiException('provider_unavailable', 422);
        }
        if ($profile->kind !== ProfileKind::Provider) {
            throw new ApiException('request_not_service', 422);
        }

        return [$profile->user, null, $profile, (int) $profile->category_id];
    }

    private function screenText(string $title, string $description): ScanResult
    {
        $titleScan = $this->guard->scan($title);
        $descScan = $this->guard->scan($description);
        $merged = $titleScan->merge($descScan);

        $blocked = [];
        if ($titleScan->isBlocked()) {
            $blocked['title'] = [__('errors.content_blocked')];
        }
        if ($descScan->isBlocked()) {
            $blocked['description'] = [__('errors.content_blocked')];
        }
        if ($blocked !== []) {
            throw new ApiException('content_blocked', 422, fields: $blocked, data: ['reasons' => $merged->reasons]);
        }

        return $merged;
    }

    private function existing(User $customer, string $clientId): ?ServiceRequest
    {
        return ServiceRequest::where('customer_id', $customer->getKey())->where('client_id', $clientId)->first();
    }

    /** RQ- and eight characters people can read out over the phone (no 0/O, 1/I/L). */
    private function number(): string
    {
        do {
            $number = 'RQ-';
            for ($i = 0; $i < 8; $i++) {
                $number .= self::NUMBER_ALPHABET[random_int(0, strlen(self::NUMBER_ALPHABET) - 1)];
            }
        } while (ServiceRequest::where('number', $number)->exists());

        return $number;
    }
}
