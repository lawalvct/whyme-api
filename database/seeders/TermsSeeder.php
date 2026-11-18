<?php

namespace Database\Seeders;

use App\Modules\Identity\Models\TermsVersion;
use Illuminate\Database\Seeder;

/**
 * Publishes the WHY ME Platform, Buyer and Seller terms and the Privacy Policy (ACC07, SAF09, DEC17), in English, from
 * database/seeders/terms/*.txt. Plain text with numbered sections: the website turns them into
 * headings. Safe to run again: a version that is already published is never changed, because
 * people may have accepted it. To publish new wording, change its version in DOCUMENTS and run it
 * again; a new Platform Terms version asks everyone to accept it. Staff can also publish from the
 * console (Terms and policies).
 *
 *   php artisan db:seed --class=TermsSeeder
 *
 * Production: run it only after the owner's lawyer has approved the text (docs/legal/README.md).
 */
class TermsSeeder extends Seeder
{
    /** @var array<string, array{0: string, 1: string}> type => [version, title] */
    public const DOCUMENTS = [
        TermsVersion::TYPE_PLATFORM => ['1.1', 'WHY ME Platform Terms'],
        TermsVersion::TYPE_BUYER => ['1.1', 'WHY ME Buyer Terms'],
        TermsVersion::TYPE_SELLER => ['1.1', 'WHY ME Seller Terms'],
        TermsVersion::TYPE_PRIVACY => ['1.0', 'WHY ME Privacy Policy'],
    ];

    public function run(): void
    {
        foreach (self::DOCUMENTS as $type => [$version, $title]) {
            $body = (string) file_get_contents(__DIR__.'/terms/'.$type.'.txt');
            TermsVersion::firstOrCreate(
                ['type' => $type, 'version' => $version, 'locale' => 'en'],
                ['title' => $title, 'body' => $body, 'published_at' => now()],
            );
        }
    }
}
