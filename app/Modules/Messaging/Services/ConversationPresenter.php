<?php

namespace App\Modules\Messaging\Services;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Models\Application;
use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\PublicMedia;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Requests\Models\ServiceRequest;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * What a conversation is about and who is on the other side, as each person
 * should see it: sellers by their business or provider name, buyers by first
 * name and last initial ("Ada O."). Phone numbers are never shown (COM01).
 */
final class ConversationPresenter
{
    /** Eager loads for listing many conversations at once. */
    public static function with(): array
    {
        return [
            'buyer',
            'seller',
            'lastMessage',
            'subject' => fn (MorphTo $morph) => $morph->morphWith([
                Listing::class => ['photos', 'sellerProfiles'],
                Profile::class => ['logo'],
                ServiceRequest::class => ['profile', 'providerProfiles'],
                Application::class => ['vacancy'],
            ]),
        ];
    }

    /**
     * @return array{type: string, id: string, kind: string|null, title: string, price_kobo: int|null, thumb: string|null, available: bool}
     */
    public function subject(Conversation $conversation): array
    {
        $subject = $conversation->subject;

        if ($subject instanceof Listing) {
            return [
                'type' => 'listing',
                'id' => $subject->id,
                'kind' => $subject->kind->value,
                'title' => $subject->title,
                'price_kobo' => $subject->price_kobo,
                'thumb' => $this->thumb($subject, $subject->photos->first()),
                'available' => $subject->mediaIsPublic(),
            ];
        }

        if ($subject instanceof Profile) {
            return [
                'type' => 'profile',
                'id' => $subject->id,
                'kind' => $subject->kind->value,
                'title' => $subject->display_name,
                'price_kobo' => null,
                'thumb' => $this->thumb($subject, $subject->logo->first()),
                'available' => $subject->mediaIsPublic(),
            ];
        }

        if ($subject instanceof ServiceRequest) {
            return [
                'type' => 'service_request',
                'id' => $subject->id,
                'kind' => 'service',
                'title' => $subject->title,
                'price_kobo' => $subject->budget_max_kobo ?? $subject->budget_min_kobo,
                'thumb' => null,
                'available' => $subject->status->isOpen(),
            ];
        }

        if ($subject instanceof Application) {
            return [
                'type' => 'job_application',
                'id' => $subject->id,
                'kind' => 'job',
                'title' => $subject->vacancy?->title ?? $subject->number,
                'price_kobo' => $subject->vacancy?->salary_max_kobo ?? $subject->vacancy?->salary_min_kobo,
                'thumb' => null,
                'available' => $subject->status->isOpen(),
            ];
        }

        return ['type' => $conversation->subject_type, 'id' => $conversation->subject_id, 'kind' => null, 'title' => '', 'price_kobo' => null, 'thumb' => null, 'available' => false];
    }

    public function otherPartyName(Conversation $conversation, User $viewer): string
    {
        if ($conversation->roleOf($viewer) === 'seller') {
            return $conversation->buyer->publicName();
        }

        $subject = $conversation->subject;

        return match (true) {
            $subject instanceof Listing => $subject->sellerProfile()?->display_name ?? $conversation->seller->publicName(),
            $subject instanceof Profile => $subject->display_name,
            $subject instanceof ServiceRequest => $subject->providerDisplayName(),
            $subject instanceof Application => $subject->vacancy?->company_name ?: $conversation->seller->publicName(),
            default => $conversation->seller->publicName(),
        };
    }

    private function thumb(Listing|Profile $owner, ?Upload $upload): ?string
    {
        if ($upload === null || $upload->approved_at === null || ! $owner->mediaIsPublic()) {
            return null;
        }

        return PublicMedia::make()->urls($owner, $upload)['thumb'];
    }
}
