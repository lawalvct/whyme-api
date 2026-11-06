<?php

namespace Tests\Feature\Taxonomy;

use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaxonomyApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class]);
    }

    public function test_it_returns_delta_state_its_lgas_and_the_prd_service_categories(): void
    {
        $response = $this->getJson('/api/v1/taxonomy')->assertOk();

        $locations = collect($response->json('data.locations'));
        $this->assertSame(1, $locations->where('type', 'state')->count());
        $this->assertSame(25, $locations->where('type', 'lga')->count());
        $this->assertTrue($locations->contains('name', 'Oshimili South'));

        $plumber = collect($response->json('data.categories'))->firstWhere('slug', 'plumber');
        $this->assertSame(['en' => 'Plumber', 'ig' => null], $plumber['name']);
    }

    public function test_both_languages_are_returned_so_the_apps_can_switch_offline(): void
    {
        Category::where('slug', 'plumber')->first()->update(['name' => ['en' => 'Plumber', 'ig' => 'Onye na-arụ ọkpọkọ']]);

        $plumber = collect($this->getJson('/api/v1/taxonomy', ['Accept-Language' => 'en'])->json('data.categories'))
            ->firstWhere('slug', 'plumber');

        $this->assertSame('Onye na-arụ ọkpọkọ', $plumber['name']['ig']);
        $this->assertSame('Plumber', $plumber['name']['en']);
    }

    public function test_inactive_entries_are_left_out(): void
    {
        Location::where('slug', 'bomadi')->first()->update(['is_active' => false]);

        $locations = collect($this->getJson('/api/v1/taxonomy')->json('data.locations'));

        $this->assertFalse($locations->contains('slug', 'bomadi'));
    }

    public function test_unchanged_data_returns_304_and_changes_produce_a_new_version(): void
    {
        $first = $this->getJson('/api/v1/taxonomy')->assertOk();
        $etag = $first->headers->get('ETag');

        $this->getJson('/api/v1/taxonomy', ['If-None-Match' => $etag])->assertStatus(304);

        Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']]);

        $this->getJson('/api/v1/taxonomy', ['If-None-Match' => $etag])
            ->assertOk()
            ->assertJsonPath('data.version', fn (string $v) => $v !== $first->json('data.version'));
    }

    public function test_category_label_falls_back_to_english(): void
    {
        $category = Category::where('slug', 'tutor')->first();

        $this->assertSame('Tutor', $category->label('ig'));
    }
}
