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
            // What WHY ME keeps from each sale, in basis points (100 = 1%). 0 until the owner decides (MON07, DEC09).
            // Public so the apps can tell sellers what they'll receive before they sell.
            'orders.commission_bps' => [0, true, 'Commission on each sale, in basis points (100 = 1%). Orders keep the rate they were placed with.'],
            // Payouts (docs/01 §8.3, §8.6). Placeholders until the owner decides (DEC15, DEC24).
            'payouts.second_approval_above_kobo' => [50_000_000, false, 'Releases above this amount (kobo; ₦500,000 by default) need a second approver with payouts.approve_high.'],
            'payouts.daily_second_approval_above_kobo' => [50_000_000, false, 'Releases to one seller in any 24 hours above this total (kobo; ₦500,000 by default) need a second approver, so splitting a deal into several orders cannot avoid it (DEC24).'],
            'payouts.cooling_off_hours' => [24, false, 'Hours a seller waits for their next payout after changing their bank account (DEC15).'],
            // STA02: release needs a verified seller. Off locally until seller verification (TRU01) can be done in the admin.
            'payouts.require_verified_seller' => [! app()->environment('local'), false, 'Release only to sellers whose documents WHY ME verified (STA02).'],
            'profiles.max_photos.basic' => [8, true, 'Shop or work photos on a free business or provider profile (MON01, DEC12: proposed, owner to confirm).'],
            'requests.max_photos.basic' => [5, true, 'Photos a customer may attach to a service request (REQ01, DEC12: proposed, owner to confirm).'],
            'jobs.free_term_days' => [30, true, 'Days the first free standard job post stays live (JOB05).'],
            // Pro plan limits and digital feature prices (MON01–MON06, DEC10–DEC13).
            'listings.cap.pro.product' => [50, true, 'Active product listings on the Vendor Pro plan (MON01, PRD §12).'],
            'listings.cap.pro.service' => [25, true, 'Active service listings on the Service Provider Pro plan (MON01, PRD §12).'],
            'listings.max_photos.pro' => [10, true, 'Photos per listing on the Pro plans (MON01, DEC12).'],
            'profiles.max_photos.pro' => [16, true, 'Shop or work photos on a Pro business or provider profile (MON01, DEC12).'],
            'billing.price.vendor_pro_30d_kobo' => [500_000, true, 'Vendor Pro 30-day plan price in kobo (₦5,000 by default, MON01, MON06).'],
            'billing.price.provider_pro_30d_kobo' => [500_000, true, 'Service Provider Pro 30-day plan price in kobo (₦5,000 by default, MON01, MON06).'],
            'billing.price.featured_listing_7d_kobo' => [150_000, true, '7-day Featured Listing placement price in kobo (₦1,500 by default, MON02, MON06).'],
            'billing.price.featured_listing_30d_kobo' => [400_000, true, '30-day Featured Listing placement price in kobo (₦4,000 by default, MON02, MON06).'],
            'billing.price.job_standard_30d_kobo' => [200_000, true, 'Standard 30-day job post price in kobo (₦2,000 by default, MON03, JOB05).'],
            'billing.price.job_featured_30d_kobo' => [280_000, true, 'Featured 30-day job post price in kobo (₦2,800 total by default, MON03, DEC10).'],
        ];

        foreach ($settings as $key => [$value, $isPublic, $description]) {
            Setting::firstOrCreate(['key' => $key], ['value' => $value, 'is_public' => $isPublic, 'description' => $description]);
        }
    }
}
