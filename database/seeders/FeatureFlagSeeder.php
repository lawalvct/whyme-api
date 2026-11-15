<?php

namespace Database\Seeders;

use App\Modules\Platform\Models\FeatureFlag;
use Illuminate\Database\Seeder;

class FeatureFlagSeeder extends Seeder
{
    /**
     * Money-related features start off; the owner switches them on from the admin console.
     */
    public function run(): void
    {
        // key => [enabled by default, visible to apps, description]
        $flags = [
            'auto_release_enabled' => [false, true, 'Release vendor funds automatically by rule (STA03, DEC07). Off until the owner approves a policy.'],
            // Gate 2 (docs/02 §8): real protected payments need written legal advice and a gateway's written
            // confirmation first. On locally so checkout can be tried with test keys.
            'protected_checkout_enabled' => [app()->environment('local'), true, 'Let buyers pay for products through WHY ME Protected Payment. Keep off in production until Gate 2 is passed.'],
            'paid_enquiries_enabled' => [false, true, 'Charge for enquiries (COM04). Off at launch.'],
            'iap_ios_enabled' => [false, true, 'Offer Apple in-app purchase for Pro, featured and job posts in the iOS app (docs/01 §8.1).'],
            'ai_moderation_enabled' => [false, false, 'Send borderline messages to the AI moderation assist (docs/05 #1).'],
            'listings_require_review' => [true, true, 'New and edited listings wait for a moderator before going live (LST06). The owner may switch this off.'],
            'profiles_require_review' => [true, true, 'New and edited business and provider profiles wait for a moderator before going live (SAF06).'],
            'vacancies_require_review' => [true, true, 'New and edited job vacancies wait for a moderator before going live (JOB01, SAF06).'],
            'signup_email_otp_enabled' => [true, true, 'Let people get their sign-up code by email instead of SMS (the phone number is still required). Accounts confirmed only by email also get sign-in and reset codes by email while this is on.'],
        ];

        foreach ($flags as $key => [$enabled, $isPublic, $description]) {
            FeatureFlag::firstOrCreate(['key' => $key], ['enabled' => $enabled, 'is_public' => $isPublic, 'description' => $description]);
        }
    }
}
