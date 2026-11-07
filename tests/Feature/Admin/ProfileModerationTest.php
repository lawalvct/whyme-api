<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Profiles\Pages\ManageProfiles;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileModerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([StaffRolesSeeder::class, LanguageSeeder::class, TaxonomySeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_a_moderator_publishes_a_profile_from_the_queue(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');
        $profile = $this->pendingProfile();

        Livewire::test(ManageProfiles::class)
            ->assertCanSeeTableRecords([$profile])
            ->callTableAction('approve', $profile);

        $this->assertSame('published', $profile->fresh()->status->value);
        $this->assertTrue(AuditLog::where('action', 'profile.approved')->exists());
    }

    public function test_rejecting_needs_a_reason_the_owner_sees(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');
        $profile = $this->pendingProfile();

        Livewire::test(ManageProfiles::class)
            ->callTableAction('reject', $profile, data: ['reason' => ''])
            ->assertHasTableActionErrors(['reason' => 'required']);

        Livewire::test(ManageProfiles::class)
            ->callTableAction('reject', $profile, data: ['reason' => 'Please remove the phone number from your description.']);

        $this->assertSame('rejected', $profile->fresh()->status->value);
        $this->assertSame('Please remove the phone number from your description.', $profile->fresh()->status_reason);
    }

    public function test_support_staff_cannot_open_the_queue(): void
    {
        $this->actingAs($this->staff('support'), 'admin')->get('/admin/profiles')->assertForbidden();
    }

    private function pendingProfile(): Profile
    {
        $profile = new Profile([
            'user_id' => User::factory()->create()->id, 'kind' => 'provider', 'display_name' => 'Emeka Electricals',
            'category_id' => Category::where('slug', 'electrician')->value('id'),
            'location_id' => Location::where('slug', 'warri-south')->value('id'),
            'about' => 'House wiring and inverter installation.',
        ]);
        $profile->status = 'pending_review';
        $profile->submitted_at = now();
        $profile->save();

        return $profile;
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
