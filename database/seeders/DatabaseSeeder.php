<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database. Safe to run more than once.
     */
    public function run(): void
    {
        $this->call([
            LanguageSeeder::class,
            FeatureFlagSeeder::class,
            SettingSeeder::class,
            StaffRolesSeeder::class,
            AdminSeeder::class,
            TaxonomySeeder::class,
            SearchSynonymSeeder::class,
        ]);

        if (app()->environment('local')) {
            $this->call([
                DraftTermsSeeder::class,
                LocalTestUsersSeeder::class,
                DemoCatalogueSeeder::class,
            ]);
        }
    }
}
