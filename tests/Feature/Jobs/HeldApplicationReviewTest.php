<?php

namespace Tests\Feature\Jobs;

use App\Filament\Resources\HeldApplications\Pages\ManageHeldApplications;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Jobs\Actions\ReviewHeldApplication;
use App\Modules\Jobs\Enums\EmploymentType;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\Application;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Media\Models\Upload;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\SettingSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Applications whose cover note ContentGuard held wait for a moderator in the console
 * (Moderation > Held job applications): delivered, the employer gets them; refused, the
 * employer never sees them and the applicant is told why (JOB03, SAF05).
 */
class HeldApplicationReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $employer;

    private User $seeker;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Upload::DISK);
        $this->seed([StaffRolesSeeder::class, SettingSeeder::class, TaxonomySeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->employer = User::factory()->create();
        $vacancy = $this->publishedVacancy($this->employer);
        $this->seeker = User::factory()->create();
        $cvId = $this->generatedCv($this->seeker);

        $id = $this->actingAs($this->seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [
                'cv_id' => $cvId,
                'cover_note' => 'I saw this job on instagram and I have run a bakery floor for five years.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'held')
            ->json('data.id');
        $this->application = Application::findOrFail($id);
    }

    public function test_a_moderator_delivers_a_held_application_and_the_employer_gets_it(): void
    {
        $this->assertSame([], $this->employerSees());

        $this->actingAs($this->staff('moderator'), 'admin');
        Livewire::test(ManageHeldApplications::class)
            ->assertCanSeeTableRecords([$this->application])
            ->callTableAction('deliver', $this->application)
            ->assertHasNoTableActionErrors();

        $fresh = $this->application->fresh();
        $this->assertSame('applied', $fresh->status->value);
        $this->assertSame([$this->application->id], $this->employerSees());
        $this->assertSame(['application_new'], UserNotification::where('user_id', $this->employer->id)->pluck('type')->map(fn ($t) => $t->value ?? $t)->all());
        $this->assertTrue(AuditLog::where('action', 'application.delivered')->where('subject_id', $this->application->id)->exists());
    }

    public function test_a_refused_application_never_reaches_the_employer_and_the_applicant_sees_why(): void
    {
        $moderator = $this->staff('moderator');
        $this->actingAs($moderator, 'admin');
        Livewire::test(ManageHeldApplications::class)
            ->callTableAction('refuse', $this->application, data: ['reason' => 'Talking about other apps is not allowed. Keep talking to employers on WHY ME.'])
            ->assertHasNoTableActionErrors();

        $fresh = $this->application->fresh();
        $this->assertSame('refused', $fresh->status->value);
        $this->assertSame([], $this->employerSees());
        $this->assertSame(0, UserNotification::where('user_id', $this->employer->id)->count());
        $this->assertSame(['application_refused'], UserNotification::where('user_id', $this->seeker->id)->pluck('type')->map(fn ($t) => $t->value ?? $t)->all());
        $this->assertTrue(AuditLog::where('action', 'application.refused')->where('subject_id', $this->application->id)->exists());

        $this->actingAs($this->seeker)->getJson("/api/v1/me/applications/{$this->application->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'refused')
            ->assertJsonPath('data.status_note', 'Talking about other apps is not allowed. Keep talking to employers on WHY ME.');
        $this->actingAs($this->employer)->getJson("/api/v1/me/applications/{$this->application->id}")->assertNotFound();

        // Deciding again does nothing.
        app(ReviewHeldApplication::class)->deliver($fresh, $moderator);
        $this->assertSame('refused', $this->application->fresh()->status->value);
    }

    public function test_a_refusal_needs_a_reason(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');
        Livewire::test(ManageHeldApplications::class)
            ->callTableAction('refuse', $this->application, data: ['reason' => ''])
            ->assertHasTableActionErrors(['reason' => 'required']);

        $this->assertSame('held', $this->application->fresh()->status->value);
    }

    public function test_only_moderators_open_the_queue(): void
    {
        // Finance and support staff are first sent to set up two-step sign-in, so check the page itself.
        foreach (['support', 'finance'] as $role) {
            $this->actingAs($this->staff($role), 'admin');
            Livewire::test(ManageHeldApplications::class)->assertForbidden();
        }

        $this->actingAs($this->staff('moderator'), 'admin');
        Livewire::test(ManageHeldApplications::class)->assertOk();
    }

    /** @return list<string> */
    private function employerSees(): array
    {
        return collect($this->actingAs($this->employer)->getJson('/api/v1/me/applications?role=employer')->assertOk()->json('data'))
            ->pluck('id')->all();
    }

    private function publishedVacancy(User $employer): Vacancy
    {
        UserCapability::firstOrCreate(
            ['user_id' => $employer->id, 'capability' => Capability::Employer],
            ['status' => 'active', 'verification_state' => 'unverified', 'activated_at' => now()],
        );
        $vacancy = new Vacancy([
            'employer_id' => $employer->id,
            'category_id' => Category::where('type', 'job')->firstOrFail()->id,
            'location_id' => Location::where('slug', 'warri-south')->value('id'),
            'title' => 'Bakery Supervisor',
            'company_name' => 'Golden Loaf Bakery',
            'employment_type' => EmploymentType::FullTime,
            'description' => 'Supervise morning baking operations and quality control in Warri.',
            'salary_min_kobo' => 12_000_000,
            'salary_max_kobo' => 18_000_000,
            'deadline_at' => now()->addDays(14),
        ]);
        $vacancy->forceFill([
            'status' => VacancyStatus::Published, 'submitted_at' => now(), 'published_at' => now(), 'expires_at' => now()->addDays(30),
        ])->save();

        return $vacancy;
    }

    private function generatedCv(User $seeker): string
    {
        $this->actingAs($seeker)->putJson('/api/v1/me/seeker', [
            'location_id' => Location::where('slug', 'warri-south')->value('id'),
            'headline' => 'Bakery & Operations Supervisor',
            'bio' => 'Experienced bakery supervisor with strong hygiene and inventory management skills.',
            'skills' => ['Inventory control', 'Team supervision'],
        ])->assertOk();

        return (string) $this->actingAs($seeker)->postJson('/api/v1/me/cvs/generate', ['title' => 'My Bakery CV'])->assertCreated()->json('data.id');
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
