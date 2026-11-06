<?php

namespace Database\Seeders;

use App\Modules\Discovery\Models\SearchSynonym;
use App\Modules\Discovery\Services\Synonyms;
use Illuminate\Database\Seeder;

class SearchSynonymSeeder extends Seeder
{
    /**
     * A starter list in English and common Nigerian usage. Staff extend it from
     * the zero-result report, and add Pidgin and Igbo terms with the reviewer.
     * Runs only on an empty table, so staff edits are never overwritten.
     */
    public function run(): void
    {
        if (SearchSynonym::exists()) {
            return;
        }

        $groups = [
            ['ac', 'air conditioner', 'aircon', 'air condition'],
            ['tv', 'television'],
            ['phone', 'mobile phone', 'handset', 'smartphone'],
            ['laptop', 'notebook computer'],
            ['generator', 'gen', 'genset'],
            ['mechanic', 'auto repair', 'car repair'],
            ['barber', 'haircut', 'hair cut'],
            ['hairdresser', 'hair stylist', 'salon'],
            ['tailor', 'fashion designer', 'seamstress'],
            ['electrician', 'wiring', 'electrical repair'],
            ['plumber', 'plumbing', 'pipe repair'],
            ['cleaner', 'cleaning'],
            ['tutor', 'lesson teacher', 'home lessons'],
            ['caterer', 'catering', 'small chops'],
            ['photographer', 'photography', 'photo shoot'],
        ];

        foreach ($groups as $terms) {
            // Seeders run without model events, so normalise here.
            SearchSynonym::create(['terms' => Synonyms::normaliseAll($terms)]);
        }

        Synonyms::forget();
    }
}
