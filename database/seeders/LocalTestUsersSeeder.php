<?php

namespace Database\Seeders;

use App\Modules\Identity\Models\TermsAcceptance;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use Illuminate\Database\Seeder;

/**
 * Local test accounts, recreated by every `php artisan migrate:fresh --seed`
 * (DatabaseSeeder calls this in the local environment only). Safe to run again:
 * existing accounts are updated, not duplicated. All passwords are 12345678.
 *
 * - The owner's own account: phone and email confirmed, selling and services on.
 * - A buyer: phone confirmed, nothing turned on (try "Start selling", buying).
 * - An email sign-up: email confirmed, phone not (try the "Confirm your phone" step).
 *
 * The demo sellers with listings are separate: php artisan db:seed --class=DemoCatalogueSeeder
 */
class LocalTestUsersSeeder extends Seeder
{
    private const PASSWORD = '12345678';

    /** @var list<array{first_name: string, last_name: string, phone: string, email: ?string, phone_verified: bool, capabilities: list<string>}> */
    private const USERS = [
        ['first_name' => 'Lawal', 'last_name' => 'Tester', 'phone' => '+2348132712715', 'email' => 'lawalthb@gmail.com',
            'phone_verified' => true, 'capabilities' => ['vendor', 'provider']],
        ['first_name' => 'Bisi', 'last_name' => 'Buyer', 'phone' => '+2348000000201', 'email' => null,
            'phone_verified' => true, 'capabilities' => []],
        ['first_name' => 'Ezinne', 'last_name' => 'Okeke', 'phone' => '+2348000000202', 'email' => 'ezinne@whyme.test',
            'phone_verified' => false, 'capabilities' => []],
    ];

    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->warn('LocalTestUsersSeeder only runs in the local environment.');

            return;
        }

        $terms = TermsVersion::published()->where('type', TermsVersion::TYPE_SELLER)->latest('published_at')->first();

        foreach (self::USERS as $account) {
            $user = User::withTrashed()->firstOrNew(['phone' => $account['phone']]);
            $user->fill([
                'first_name' => $account['first_name'],
                'last_name' => $account['last_name'],
                'email' => $account['email'],
                'password' => self::PASSWORD,
            ]);
            $user->forceFill([
                'deleted_at' => null,
                'status' => 'active',
                'phone_verified_at' => $account['phone_verified'] ? ($user->phone_verified_at ?? now()) : null,
                'email_verified_at' => $account['email'] !== null ? ($user->email_verified_at ?? now()) : null,
            ])->save();

            foreach ($account['capabilities'] as $capability) {
                if ($user->capabilities()->where('capability', $capability)->exists()) {
                    continue;
                }
                $acceptance = $terms ? TermsAcceptance::create([
                    'user_id' => $user->id, 'terms_version_id' => $terms->id, 'locale' => $terms->locale, 'accepted_at' => now(),
                ]) : null;
                UserCapability::create([
                    'user_id' => $user->id, 'capability' => $capability, 'status' => 'active',
                    'verification_state' => 'unverified', 'terms_acceptance_id' => $acceptance?->id, 'activated_at' => now(),
                ]);
            }
        }

        $this->command?->info('Local test accounts ready (password 12345678): 08132712715 (you), 08000000201 (buyer), 08000000202 (email sign-up, phone not confirmed).');
    }
}
