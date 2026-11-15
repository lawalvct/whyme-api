<?php

namespace Database\Seeders;

use App\Modules\Taxonomy\Enums\CategoryType;
use App\Modules\Taxonomy\Enums\LocationType;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class TaxonomySeeder extends Seeder
{
    /**
     * Delta State's 25 local government areas (official list).
     */
    private const DELTA_LGAS = [
        'Aniocha North', 'Aniocha South', 'Bomadi', 'Burutu', 'Ethiope East', 'Ethiope West',
        'Ika North East', 'Ika South', 'Isoko North', 'Isoko South', 'Ndokwa East', 'Ndokwa West',
        'Okpe', 'Oshimili North', 'Oshimili South', 'Patani', 'Sapele', 'Udu', 'Ughelli North',
        'Ughelli South', 'Ukwuani', 'Uvwie', 'Warri North', 'Warri South', 'Warri South West',
    ];

    /**
     * Product categories for the marketplace catalogue. Igbo names are left empty until
     * the native reviewer supplies them (DEC20); English shows meanwhile.
     */
    private const PRODUCT_CATEGORIES = [
        'Phones & gadgets', 'Electronics & appliances', 'Fashion', 'Home & kitchen',
        'Health & beauty', 'Food & groceries', 'Vehicles & parts', 'Building materials',
        'Babies & kids', 'Other products',
    ];

    /**
     * Service categories named in the PRD (LST01). Igbo names are left empty until
     * the native reviewer supplies them (DEC20); English shows meanwhile.
     */
    private const SERVICE_CATEGORIES = [
        'Electrician', 'Plumber', 'Mechanic', 'Painter', 'Carpenter', 'Cleaner',
        'Hairdresser / Barber', 'Phone technician', 'AC technician', 'Tutor',
        'Photographer', 'Caterer', 'Construction worker', 'Other services',
    ];

    /**
     * Job categories for vacancies.
     */
    private const JOB_CATEGORIES = [
        'Sales & retail', 'Hospitality & catering', 'Technical & trades', 'Office & admin',
        'Driving & logistics', 'Education & tutoring', 'Health & care', 'Other jobs',
    ];

    /**
     * Pilot geography and launch categories. Safe to run again: existing rows are kept.
     */
    public function run(): void
    {
        $delta = Location::firstOrCreate(
            ['parent_id' => null, 'slug' => 'delta'],
            ['type' => LocationType::State, 'name' => 'Delta'],
        );

        foreach (self::DELTA_LGAS as $index => $name) {
            Location::firstOrCreate(
                ['parent_id' => $delta->id, 'slug' => Str::slug($name)],
                ['type' => LocationType::Lga, 'name' => $name, 'sort' => $index],
            );
        }

        foreach (self::PRODUCT_CATEGORIES as $index => $name) {
            Category::firstOrCreate(
                ['type' => CategoryType::Product, 'slug' => Str::slug($name)],
                ['name' => ['en' => $name, 'ig' => null], 'sort' => $index],
            );
        }

        foreach (self::SERVICE_CATEGORIES as $index => $name) {
            Category::firstOrCreate(
                ['type' => CategoryType::Service, 'slug' => Str::slug($name)],
                ['name' => ['en' => $name, 'ig' => null], 'sort' => $index],
            );
        }

        foreach (self::JOB_CATEGORIES as $index => $name) {
            Category::firstOrCreate(
                ['type' => CategoryType::Job, 'slug' => Str::slug($name)],
                ['name' => ['en' => $name, 'ig' => null], 'sort' => $index],
            );
        }

        TaxonomySnapshot::forget();
    }
}
