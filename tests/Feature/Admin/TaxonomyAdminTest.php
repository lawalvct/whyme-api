<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\Locations\Pages\ManageLocations;
use App\Modules\Identity\Models\Admin;
use App\Modules\Taxonomy\Models\Category;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TaxonomyAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([StaffRolesSeeder::class, LanguageSeeder::class, TaxonomySeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_a_moderator_can_add_a_bilingual_category(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');

        Livewire::test(ManageCategories::class)
            ->callAction('create', data: [
                'type' => 'service',
                'name' => ['en' => 'Welder', 'ig' => null],
                'slug' => 'welder',
                'sort' => 20,
                'is_active' => true,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(['en' => 'Welder', 'ig' => null], Category::where('slug', 'welder')->first()->name);
    }

    public function test_slugs_must_be_unique_within_a_category_type(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');

        Livewire::test(ManageCategories::class)
            ->callAction('create', data: [
                'type' => 'service',
                'name' => ['en' => 'Plumber again'],
                'slug' => 'plumber',
                'sort' => 0,
                'is_active' => true,
            ])
            ->assertHasActionErrors(['slug' => 'unique']);
    }

    public function test_the_location_screen_lists_delta_lgas(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');

        Livewire::test(ManageLocations::class)->assertSee('Oshimili South');
    }

    public function test_staff_without_taxonomy_permission_are_refused(): void
    {
        $this->actingAs($this->staff('support'), 'admin')
            ->get('/admin/categories')
            ->assertForbidden();
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
