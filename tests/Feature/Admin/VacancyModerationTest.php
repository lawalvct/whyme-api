<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Vacancies\Pages\ManageVacancies;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Jobs\Enums\EmploymentType;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\SettingSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class VacancyModerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([StaffRolesSeeder::class, SettingSeeder::class, TaxonomySeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_the_queue_shows_pending_vacancies_and_a_moderator_approves_one(): void
    {
        $moderator = $this->staff('moderator');
        $vacancy = $this->pendingVacancy(['moderation_flags' => ['social_app']]);
        $this->actingAs($moderator, 'admin');

        Livewire::test(ManageVacancies::class)
            ->assertCanSeeTableRecords([$vacancy])
            ->callTableAction('approve', $vacancy)
            ->assertHasNoTableActionErrors();

        $this->assertSame(VacancyStatus::Published, $vacancy->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'vacancy.approved',
            'actor_type' => 'admin',
            'actor_id' => (string) $moderator->id,
            'subject_id' => $vacancy->id,
        ]);
    }

    public function test_rejecting_needs_a_reason_that_the_employer_sees(): void
    {
        $vacancy = $this->pendingVacancy();
        $this->actingAs($this->staff('moderator'), 'admin');

        Livewire::test(ManageVacancies::class)
            ->callTableAction('reject', $vacancy, data: ['reason' => ''])
            ->assertHasTableActionErrors(['reason' => 'required']);

        Livewire::test(ManageVacancies::class)
            ->callTableAction('reject', $vacancy, data: ['reason' => 'Please remove the WhatsApp request from the description.'])
            ->assertHasNoTableActionErrors();

        $vacancy->refresh();
        $this->assertSame(VacancyStatus::Rejected, $vacancy->status);
        $this->assertSame('Please remove the WhatsApp request from the description.', $vacancy->status_reason);
        $this->assertSame(2, $vacancy->version);
    }

    public function test_finance_staff_cannot_moderate_vacancies(): void
    {
        $this->actingAs($this->staff('finance'), 'admin')
            ->get('/admin/vacancies')
            ->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function pendingVacancy(array $attributes = []): Vacancy
    {
        $employer = User::factory()->create();
        UserCapability::create([
            'user_id' => $employer->id,
            'capability' => Capability::Employer,
            'status' => 'active',
            'verification_state' => 'unverified',
            'activated_at' => now(),
        ]);

        $category = Category::where('type', 'job')->firstOrFail();
        $vacancy = new Vacancy([
            'employer_id' => $employer->id,
            'category_id' => $category->id,
            'location_id' => Location::where('slug', 'warri-south')->value('id'),
            'title' => 'Bakery Assistant',
            'company_name' => 'Golden Loaf Bakery',
            'employment_type' => EmploymentType::FullTime,
            'description' => 'Assist with mixing, baking and packaging fresh bread every morning.',
            'deadline_at' => now()->addDays(10),
        ]);
        $vacancy->forceFill(['status' => VacancyStatus::PendingReview, 'submitted_at' => now(), ...$attributes])->save();

        return $vacancy;
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
