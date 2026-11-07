<?php

namespace Database\Seeders;

use App\Modules\Platform\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    /**
     * Owner-editable values. Existing values are never overwritten.
     */
    public function run(): void
    {
        $settings = [
            'app.min_version.android' => ['0.0.0', false, 'Oldest Android app version allowed to call the API.'],
            'app.min_version.ios' => ['0.0.0', false, 'Oldest iOS app version allowed to call the API.'],
            'support.contact' => [null, true, 'How users reach WHY ME support (DEC22). Shown in the apps.'],
            'listings.cap.basic.product' => [5, true, 'Active product listings on the free Vendor Basic plan (PRD §12).'],
            'listings.cap.basic.service' => [3, true, 'Active service listings on the free Service Provider Basic plan (PRD §12).'],
            'listings.max_photos.basic' => [5, true, 'Photos per listing on the free plans (MON01, DEC12: proposed, owner to confirm).'],
            'profiles.max_photos.basic' => [8, true, 'Shop or work photos on a free business or provider profile (MON01, DEC12: proposed, owner to confirm).'],
        ];

        foreach ($settings as $key => [$value, $isPublic, $description]) {
            Setting::firstOrCreate(['key' => $key], ['value' => $value, 'is_public' => $isPublic, 'description' => $description]);
        }
    }
}
