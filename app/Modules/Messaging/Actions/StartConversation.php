<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Models\Application;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Requests\Models\ServiceRequest;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * "Message seller" on a listing, a business/provider page, a service request,
 * or a job application: opens the conversation, or reopens the one already open about it.
 */
class StartConversation
{
    /**
     * @param  'listing'|'profile'|'service_request'|'job_application'  $type
     */
    public function handle(User $buyer, string $type, string $id): Conversation
    {
        if ($type === 'service_request') {
            $serviceRequest = ServiceRequest::for($buyer)->findOrFail($id);

            $keys = [
                'subject_type' => 'service_request',
                'subject_id' => $serviceRequest->getKey(),
                'buyer_id' => $serviceRequest->customer_id,
            ];

            try {
                return Conversation::firstOrCreate($keys, ['seller_id' => $serviceRequest->provider_id]);
            } catch (UniqueConstraintViolationException) {
                return Conversation::where($keys)->firstOrFail();
            }
        }

        if ($type === 'job_application') {
            $application = Application::for($buyer)->findOrFail($id);

            $keys = [
                'subject_type' => 'job_application',
                'subject_id' => $application->getKey(),
                'buyer_id' => $application->applicant_id,
            ];

            try {
                return Conversation::firstOrCreate($keys, ['seller_id' => $application->employer_id]);
            } catch (UniqueConstraintViolationException) {
                return Conversation::where($keys)->firstOrFail();
            }
        }

        $sellerId = match ($type) {
            'listing' => Listing::published()->findOrFail($id)->seller_id,
            'profile' => Profile::published()->findOrFail($id)->user_id,
            default => throw new ModelNotFoundException,
        };

        if ($sellerId === $buyer->getKey()) {
            throw new ApiException('cannot_message_yourself', 422);
        }

        $keys = ['subject_type' => $type, 'subject_id' => $id, 'buyer_id' => $buyer->getKey()];

        try {
            return Conversation::firstOrCreate($keys, ['seller_id' => $sellerId]);
        } catch (UniqueConstraintViolationException) {
            // Two taps at once: the other request created it.
            return Conversation::where($keys)->firstOrFail();
        }
    }
}
