<?php

namespace App\Modules\Catalogue\Support;

use App\Modules\Platform\Services\Settings;

/**
 * Free-plan image limits (MON01, DEC12): owner-tunable settings. Pro plans
 * raise them when subscriptions arrive.
 */
final class PhotoLimits
{
    public function __construct(private readonly Settings $settings) {}

    public function listing(): int
    {
        return (int) $this->settings->get('listings.max_photos.basic', 5);
    }

    public function profile(): int
    {
        return (int) $this->settings->get('profiles.max_photos.basic', 8);
    }

    public function request(): int
    {
        return (int) $this->settings->get('requests.max_photos.basic', 5);
    }
}
