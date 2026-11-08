<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * "Message seller" on a listing or a business/provider page: opens the
 * conversation, or reopens the one this person already has about it.
 * Only published things can be asked about.
 */
class StartConversation
{
    /**
     * @param  'listing'|'profile'  $type
     */
    public function handle(User $buyer, string $type, string $id): Conversation
    {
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
