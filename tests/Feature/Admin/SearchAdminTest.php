<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Listings\Pages\ManageListings;
use App\Filament\Resources\SearchMisses\Pages\ManageSearchMisses;
use App\Filament\Resources\SearchSynonyms\Pages\ManageSearchSynonyms;
use App\Modules\Discovery\Models\SearchMiss;
use App\Modules\Discovery\Models\SearchSynonym;
use App\Modules\Discovery\Services\Synonyms;
use App\Modules\Identity\Models\Admin;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\StaffRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SearchAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([StaffRolesSeeder::class, LanguageSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_a_moderator_adds_a_synonym_group_stored_in_search_form(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');
        app(Synonyms::class)->map();

        Livewire::test(ManageSearchSynonyms::class)
            ->callAction('create', data: ['terms' => ['Ọkụ', 'Light!', 'NEPA light']])
            ->assertHasNoActionErrors();

        $this->assertSame(['oku', 'light', 'nepa light'], SearchSynonym::sole()->terms);
        $this->assertSame(['oku', 'light', 'nepa light'], app(Synonyms::class)->map()['nepa light']);
    }

    public function test_a_group_needs_at_least_two_words(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');

        Livewire::test(ManageSearchSynonyms::class)
            ->callAction('create', data: ['terms' => ['generator']])
            ->assertHasActionErrors(['terms']);
    }

    public function test_the_zero_result_report_lists_the_most_searched_first(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');
        SearchMiss::create(['query' => 'okada parts', 'kind' => 'any', 'misses' => 3, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        SearchMiss::create(['query' => 'keke napep', 'kind' => 'any', 'misses' => 9, 'first_seen_at' => now(), 'last_seen_at' => now()]);

        Livewire::test(ManageSearchMisses::class)->assertSeeInOrder(['keke napep', 'okada parts']);
    }

    public function test_staff_without_the_permission_are_refused(): void
    {
        $this->actingAs($this->staff('support'), 'admin');

        $this->get('/admin/search-synonyms')->assertForbidden();
        $this->get('/admin/search-misses')->assertForbidden();
    }

    public function test_the_review_queue_still_renders_with_the_photo_column(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');

        Livewire::test(ManageListings::class)->assertSuccessful();
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
