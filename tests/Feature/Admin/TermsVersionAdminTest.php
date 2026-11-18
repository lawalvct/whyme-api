<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\TermsVersions\Pages\ManageTermsVersions;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\TermsAcceptances;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\StaffRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/** Terms and policies in the staff console: drafts, publishing, and who may do it (DEC17). */
class TermsVersionAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([StaffRolesSeeder::class, LanguageSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_only_the_super_admin_can_open_it(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin')->get('/admin/terms-versions')->assertForbidden();
        // The super-admin is first sent to set up two-step sign-in, so check the page itself.
        $this->actingAs($this->staff('super-admin'), 'admin');
        Livewire::test(ManageTermsVersions::class)->assertOk();
    }

    public function test_a_new_version_is_a_draft_until_published_and_then_people_are_asked_to_accept_it(): void
    {
        $user = User::factory()->create();
        $old = TermsVersion::create(['type' => 'platform', 'version' => '1.0', 'locale' => 'en', 'title' => 'WHY ME Platform Terms', 'body' => str_repeat('Old text. ', 30), 'published_at' => now()->subDay()]);
        app(TermsAcceptances::class)->accept($user);

        $admin = $this->staff('super-admin');
        $this->actingAs($admin, 'admin');

        Livewire::test(ManageTermsVersions::class)
            ->callAction('create', data: [
                'type' => 'platform', 'locale' => 'en', 'version' => '1.0',
                'title' => 'WHY ME Platform Terms', 'body' => str_repeat('New text. ', 30),
            ])
            ->assertHasActionErrors(['version' => 'unique']);

        Livewire::test(ManageTermsVersions::class)
            ->callAction('create', data: [
                'type' => 'platform', 'locale' => 'en', 'version' => '1.1',
                'title' => 'WHY ME Platform Terms', 'body' => str_repeat('New text. ', 30),
            ])
            ->assertHasNoActionErrors();

        $draft = TermsVersion::where('version', '1.1')->firstOrFail();
        $this->assertNull($draft->published_at);

        // A draft changes nothing for people.
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/me')->assertJsonPath('data.pending_terms', []);
        $this->getJson('/api/v1/terms/platform')->assertJsonPath('data.version', '1.0');

        Livewire::test(ManageTermsVersions::class)
            ->callTableAction('publish', $draft)
            ->assertHasNoTableActionErrors();

        $this->assertNotNull($draft->fresh()->published_at);
        $this->getJson('/api/v1/terms/platform')->assertJsonPath('data.version', '1.1');
        $this->getJson('/api/v1/me')->assertJsonPath('data.pending_terms', ['platform']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'terms.published', 'subject_id' => (string) $draft->id]);

        // Published text is locked: no edit, no delete.
        Livewire::test(ManageTermsVersions::class)
            ->assertTableActionHidden('edit', $draft->fresh())
            ->assertTableActionHidden('delete', $draft->fresh())
            ->assertTableActionHidden('publish', $old);

    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
