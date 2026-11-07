<?php

namespace Database\Seeders;

use App\Modules\Catalogue\Actions\CreateListing;
use App\Modules\Catalogue\Actions\ModerateListing;
use App\Modules\Catalogue\Actions\ModerateProfile;
use App\Modules\Catalogue\Actions\SaveProfile;
use App\Modules\Catalogue\Actions\SubmitListing;
use App\Modules\Catalogue\Actions\SubmitProfile;
use App\Modules\Catalogue\Enums\ProfileKind;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Media\Actions\StoreUpload;
use App\Modules\Media\Enums\UploadPurpose;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Local demo content for building and testing screens: three sellers with
 * published profiles, listings and generated photos, all created through the
 * real actions (upload processing, screening, moderation). Never runs outside
 * the local environment. Sign in as any seller with password `password`.
 *
 *   php artisan db:seed --class=DemoCatalogueSeeder
 */
class DemoCatalogueSeeder extends Seeder
{
    private const SELLERS = [
        [
            'first_name' => 'Ada', 'last_name' => 'Okafor', 'phone' => '+2348000000101', 'capabilities' => ['vendor'],
            'profile' => ['kind' => 'business', 'display_name' => 'Ada Phones & Gadgets', 'category' => 'phones-gadgets', 'location' => 'warri-south',
                'about' => 'Original phones, chargers and accessories. Every phone is tested in front of you before you pay.',
                'opening_hours' => ['mon' => [['open' => '08:00', 'close' => '19:00']], 'tue' => [['open' => '08:00', 'close' => '19:00']], 'wed' => [['open' => '08:00', 'close' => '19:00']], 'thu' => [['open' => '08:00', 'close' => '19:00']], 'fri' => [['open' => '08:00', 'close' => '19:00']], 'sat' => [['open' => '09:00', 'close' => '17:00']], 'sun' => []]],
            'listings' => [
                ['product', 'phones-gadgets', 'Tecno Spark 20, 128GB', 'Brand new, sealed box, one year warranty. Black and gold available.', 145_000],
                ['product', 'phones-gadgets', 'Samsung Galaxy A15', 'Brand new. 6GB RAM, 128GB storage, 50MP camera, big battery.', 189_000],
                ['product', 'phones-gadgets', 'Oraimo 20,000mAh power bank', 'Fast charging, two USB ports. Charges a phone about four times.', 18_500],
                ['product', 'phones-gadgets', 'Infinix Hot 40i', 'Neatly used, clean screen, original charger included.', 98_000],
            ],
        ],
        [
            'first_name' => 'Emeka', 'last_name' => 'Nwosu', 'phone' => '+2348000000102', 'capabilities' => ['provider'],
            'profile' => ['kind' => 'provider', 'display_name' => 'Emeka Electricals', 'category' => 'electrician', 'location' => 'uvwie',
                'about' => 'House wiring, fault finding, inverter and solar installation. Ten years of work across Warri and Effurun.',
                'years_experience' => 10, 'rate_note' => 'Inspection from ₦5,000', 'availability_note' => 'Mon to Sat, 8am to 6pm'],
            'listings' => [
                ['service', 'electrician', 'House rewiring', 'Full or partial rewiring with quality cables and a neat finish.', 150_000],
                ['service', 'electrician', 'Inverter and solar installation', 'Sizing, installation and setup of inverters, batteries and panels.', 80_000],
                ['service', 'electrician', 'Fault finding and repairs', 'Tripping breakers, dead sockets, burning smells: found and fixed.', 7_500],
            ],
        ],
        [
            'first_name' => 'Grace', 'last_name' => 'Edafe', 'phone' => '+2348000000103', 'capabilities' => ['provider'],
            'profile' => ['kind' => 'provider', 'display_name' => 'Grace Hair Studio', 'category' => 'hairdresser-barber', 'location' => 'oshimili-south',
                'about' => 'Braids, weaves, natural hair care and bridal styling in Asaba. Home service available on request.',
                'years_experience' => 6, 'rate_note' => 'Braids from ₦8,000', 'availability_note' => 'Tue to Sun, 9am to 7pm'],
            'listings' => [
                ['service', 'hairdresser-barber', 'Knotless braids', 'Small, medium or large. Hair extensions available at extra cost.', 15_000],
                ['service', 'hairdresser-barber', 'Bridal hair styling', 'Trial session plus styling on the wedding day.', 45_000],
            ],
        ],
    ];

    private const PRODUCT_CATEGORIES = [
        'phones-gadgets' => 'Phones & gadgets',
        'fashion' => 'Fashion',
        'home-kitchen' => 'Home & kitchen',
        'food-groceries' => 'Food & groceries',
    ];

    private const COLOURS = [[2, 127, 69], [231, 163, 58], [29, 78, 216], [185, 28, 28], [109, 40, 217], [15, 118, 110]];

    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->warn('DemoCatalogueSeeder only runs locally.');

            return;
        }
        if (User::where('phone', self::SELLERS[0]['phone'])->exists()) {
            $this->command?->info('Demo catalogue already seeded.');

            return;
        }

        // Process uploads and publish images inline instead of waiting for a queue worker.
        config(['queue.default' => 'sync']);

        foreach (self::PRODUCT_CATEGORIES as $slug => $name) {
            Category::firstOrCreate(['type' => 'product', 'slug' => $slug], ['name' => ['en' => $name, 'ig' => null], 'is_active' => true]);
        }
        TaxonomySnapshot::forget();

        $moderator = Admin::firstOrCreate(
            ['email' => 'demo-moderator@whyme.test'],
            ['name' => 'Demo moderator', 'password' => Str::random(40)],
        );

        foreach (self::SELLERS as $i => $seller) {
            $this->seedSeller($seller, $i, $moderator);
        }

        $this->command?->info('Demo sellers: '.implode(', ', array_column(self::SELLERS, 'phone')).' (password: password)');
    }

    /**
     * @param  array<string, mixed>  $seller
     */
    private function seedSeller(array $seller, int $index, Admin $moderator): void
    {
        $user = User::create(['first_name' => $seller['first_name'], 'last_name' => $seller['last_name'], 'phone' => $seller['phone'], 'password' => 'password']);
        $user->forceFill(['phone_verified_at' => now()])->save();
        foreach ($seller['capabilities'] as $capability) {
            UserCapability::create([
                'user_id' => $user->id, 'capability' => $capability, 'status' => 'active',
                'verification_state' => $index === 1 ? 'verified' : 'unverified', 'activated_at' => now(),
            ]);
        }
        $user = $user->fresh();

        $p = $seller['profile'];
        $kind = ProfileKind::from($p['kind']);
        $profile = app(SaveProfile::class)->handle($user, $kind, [
            ...$p,
            'category_id' => $this->category($p['category']),
            'location_id' => $this->location($p['location']),
            'service_area_ids' => isset($p['years_experience']) ? [$this->location($p['location'])] : null,
            'logo_id' => $this->photo($user, $p['display_name'], $index),
            'photo_ids' => [$this->photo($user, 'Our work', $index + 1), $this->photo($user, 'Our place', $index + 2)],
        ]);
        $profile = app(SubmitProfile::class)->handle($user, $profile, $profile->version);
        app(ModerateProfile::class)->approve($profile, $moderator);

        foreach ($seller['listings'] as $n => [$listingKind, $category, $title, $description, $naira]) {
            $listing = app(CreateListing::class)->handle($user, [
                'kind' => $listingKind,
                'category_id' => $this->category($category),
                'location_id' => $this->location($p['location']),
                'title' => $title,
                'description' => $description,
                'price_kobo' => $naira * 100,
                'quantity' => $listingKind === 'product' ? 5 : null,
                'fulfilment' => $listingKind === 'product' ? ['pickup', 'delivery'] : null,
                'photo_ids' => [$this->photo($user, $title, $index + $n), $this->photo($user, $title, $index + $n + 3)],
            ]);
            $listing = app(SubmitListing::class)->handle($user, $listing, $listing->version);
            app(ModerateListing::class)->approve($listing, $moderator);
        }
    }

    private function category(string $slug): int
    {
        return (int) Category::where('slug', $slug)->value('id');
    }

    private function location(string $slug): int
    {
        return (int) Location::where('slug', $slug)->value('id');
    }

    /**
     * A generated 1200×900 placeholder photo: a colour field with the caption,
     * uploaded and processed like a real one.
     */
    private function photo(User $owner, string $caption, int $colour): string
    {
        [$r, $g, $b] = self::COLOURS[$colour % count(self::COLOURS)];
        $small = imagecreatetruecolor(240, 180);
        imagefilledrectangle($small, 0, 0, 240, 180, imagecolorallocate($small, $r, $g, $b));
        imagefilledrectangle($small, 0, 120, 240, 180, imagecolorallocate($small, (int) ($r * 0.8), (int) ($g * 0.8), (int) ($b * 0.8)));
        $white = imagecolorallocate($small, 255, 255, 255);
        foreach (str_split(Str::limit($caption, 56, ''), 28) as $line => $text) {
            imagestring($small, 5, 12, 20 + $line * 18, $text, $white);
        }

        $image = imagecreatetruecolor(1200, 900);
        imagecopyresampled($image, $small, 0, 0, 0, 0, 1200, 900, 240, 180);
        $path = tempnam(sys_get_temp_dir(), 'demo').'.jpg';
        imagejpeg($image, $path, 85);

        $upload = app(StoreUpload::class)->handle(
            $owner,
            UploadPurpose::ListingPhoto,
            new UploadedFile($path, 'demo.jpg', 'image/jpeg', null, true),
            null,
        );

        return $upload->id;
    }
}
