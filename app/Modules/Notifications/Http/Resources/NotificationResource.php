<?php

namespace App\Modules\Notifications\Http\Resources;

use App\Modules\Notifications\Models\UserNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UserNotification
 */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            /** money (always on), requests, jobs, listings or plans. */
            'category' => $this->category,
            /** In the reader's language (Accept-Language). */
            'title' => $this->title(),
            'body' => $this->body(),
            /** A path on the website, e.g. /orders/{id}; the apps open the same screen. */
            'link' => $this->link,
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
