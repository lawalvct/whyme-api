<?php

namespace Tests\Feature\Jobs;

use App\Filament\Resources\Vacancies\Pages\ViewVacancy;
use App\Filament\Resources\Vacancies\RelationManagers\ApplicationsRelationManager;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Jobs\Enums\ApplicationStatus;
use App\Modules\Jobs\Enums\EmploymentType;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\Application;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Media\Models\Upload;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\SettingSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ApplicationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Upload::DISK);
        $this->seed([StaffRolesSeeder::class, SettingSeeder::class, TaxonomySeeder::class]);
    }

    public function test_seeker_applies_with_cv_and_idempotent_replay_returns_same_application(): void
    {
        $employer = User::factory()->create(['first_name' => 'Kelechi', 'last_name' => 'Eze']);
        $vacancy = $this->publishedVacancy($employer);

        $seeker = User::factory()->create(['first_name' => 'Ngozi', 'last_name' => 'Okonkwo']);
        $cvId = $this->createGeneratedCvFor($seeker);

        $clientId = (string) Str::ulid();
        $clientCreatedAt = now()->subMinutes(15)->toIso8601String();

        $res = $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [
                'client_id' => $clientId,
                'cv_id' => $cvId,
                'cover_note' => 'I have four years of experience managing bakery inventory and morning shifts in Warri.',
                'client_created_at' => $clientCreatedAt,
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()
            ->assertJsonPath('data.status', ApplicationStatus::Applied->value)
            ->assertJsonPath('data.role', 'applicant')
            ->assertJsonPath('data.vacancy.id', $vacancy->id)
            ->assertJsonPath('data.applicant.name', 'Ngozi O.')
            ->assertJsonPath('data.cv.id', $cvId);

        $applicationId = $res->json('data.id');
        $this->assertNotNull($res->json('data.client_created_at'));
        $this->assertNotNull($res->json('data.submitted_at'));
        $this->assertStringStartsWith('AP-', (string) $res->json('data.number'));

        // Replaying with the same client_id returns the exact same application (AT08).
        $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [
                'client_id' => $clientId,
                'cv_id' => $cvId,
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()
            ->assertJsonPath('data.id', $applicationId);

        $this->assertSame(1, Application::count());

        // Employer sees applications_count = 1 on their vacancy.
        $this->actingAs($employer)
            ->getJson("/api/v1/me/vacancies/{$vacancy->id}")
            ->assertOk()
            ->assertJsonPath('data.applications_count', 1);
    }

    public function test_submit_rechecks_open_vacancy_deadline_own_job_cv_and_content_guard(): void
    {
        $employer = User::factory()->create();
        $vacancy = $this->publishedVacancy($employer);

        // Cannot apply to own job.
        $this->actingAs($employer)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'cannot_apply_own_job');

        $seeker = User::factory()->create();

        // Cannot apply without a CV.
        $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'cv_required');

        $this->createGeneratedCvFor($seeker);

        // Cover note with phone number is blocked (COM01).
        $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [
                'cover_note' => 'Call me on 08031234567 for an immediate start.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked');

        // Past-deadline vacancy is rejected on submit (AT11).
        $expiredVacancy = $this->publishedVacancy($employer, [
            'title' => 'Past Deadline Cashier',
            'deadline_at' => now()->subMinute(),
        ]);

        $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$expiredVacancy->id}/apply", [
                'client_created_at' => now()->subHours(3)->toIso8601String(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'job_closed');

        // Closed vacancy is rejected on submit (AT11).
        $closedVacancy = $this->publishedVacancy($employer, [
            'title' => 'Closed Storekeeper',
            'status' => VacancyStatus::Closed,
            'closed_at' => now(),
        ]);

        $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$closedVacancy->id}/apply", [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'job_closed');
    }

    public function test_one_application_per_vacancy_and_withdrawal_is_final(): void
    {
        $employer = User::factory()->create();
        $vacancy = $this->publishedVacancy($employer);

        $seeker = User::factory()->create();
        $this->createGeneratedCvFor($seeker);

        $applicationId = $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [])
            ->assertCreated()
            ->json('data.id');

        // Duplicate application is rejected.
        $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'already_applied');

        // Seeker withdraws application.
        $this->actingAs($seeker)
            ->postJson("/api/v1/me/applications/{$applicationId}/withdraw", [
                'version' => 1,
                'note' => 'Accepted another role closer to home.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ApplicationStatus::Withdrawn->value)
            ->assertJsonPath('data.version', 2);

        // Withdrawal is final for that vacancy.
        $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'already_applied');
    }

    public function test_employer_reviews_shortlists_and_decides_on_applicants_with_version_checks(): void
    {
        $employer = User::factory()->create();
        $vacancy = $this->publishedVacancy($employer);

        $seeker = User::factory()->create();
        $this->createGeneratedCvFor($seeker);

        $applicationId = $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [
                'cover_note' => 'Ready to start this week.',
            ])
            ->assertCreated()
            ->json('data.id');

        // Employer lists applications on this vacancy.
        $this->actingAs($employer)
            ->getJson("/api/v1/me/vacancies/{$vacancy->id}/applications")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $applicationId)
            ->assertJsonPath('data.0.role', 'employer');

        // Employer marks as reviewing.
        $this->actingAs($employer)
            ->postJson("/api/v1/me/applications/{$applicationId}/review", ['version' => 1])
            ->assertOk()
            ->assertJsonPath('data.status', ApplicationStatus::Reviewing->value)
            ->assertJsonPath('data.version', 2);

        // Stale version returns 409 conflict with fresh state.
        $this->actingAs($employer)
            ->postJson("/api/v1/me/applications/{$applicationId}/shortlist", ['version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'conflict')
            ->assertJsonPath('data.version', 2);

        // Employer shortlists then accepts with a note.
        $this->actingAs($employer)
            ->postJson("/api/v1/me/applications/{$applicationId}/shortlist", ['version' => 2])
            ->assertOk()
            ->assertJsonPath('data.status', ApplicationStatus::Shortlisted->value)
            ->assertJsonPath('data.version', 3);

        $this->actingAs($employer)
            ->postJson("/api/v1/me/applications/{$applicationId}/accept", [
                'version' => 3,
                'note' => 'Welcome aboard! Let us confirm your start date in chat.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ApplicationStatus::Accepted->value)
            ->assertJsonPath('data.status_note', 'Welcome aboard! Let us confirm your start date in chat.')
            ->assertJsonPath('data.version', 4);
    }

    public function test_employer_streams_submitted_cv_via_signed_url_even_after_seeker_deletes_cv_and_others_cannot(): void
    {
        $employer = User::factory()->create();
        $otherEmployer = User::factory()->create();
        $vacancy = $this->publishedVacancy($employer);

        $seeker = User::factory()->create();
        $cvId = $this->createGeneratedCvFor($seeker);

        $applicationId = $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", ['cv_id' => $cvId])
            ->assertCreated()
            ->json('data.id');

        // Seeker removes the CV from their active list; the underlying file stays for the submitted application.
        $this->actingAs($seeker)
            ->deleteJson("/api/v1/me/cvs/{$cvId}")
            ->assertNoContent();

        // Unrelated employer gets 404 when trying to view the application (AT13).
        $this->actingAs($otherEmployer)
            ->getJson("/api/v1/me/applications/{$applicationId}")
            ->assertNotFound();

        // Unsigned CV URL is forbidden (AT13).
        $this->get("/api/v1/applications/{$applicationId}/cv")
            ->assertForbidden();

        // Addressing employer gets a short-lived signed download_url and streams the PDF.
        $downloadUrl = $this->actingAs($employer)
            ->getJson("/api/v1/me/applications/{$applicationId}")
            ->assertOk()
            ->json('data.cv.download_url');

        $this->assertNotEmpty($downloadUrl);

        $stream = $this->get($downloadUrl);
        $stream->assertOk();
        $this->assertSame('application/pdf', $stream->headers->get('Content-Type'));
    }

    public function test_employer_and_applicant_can_open_linked_chat_on_application(): void
    {
        $employer = User::factory()->create(['first_name' => 'Tega', 'last_name' => 'Dafinone']);
        $vacancy = $this->publishedVacancy($employer);

        $seeker = User::factory()->create(['first_name' => 'Amaka', 'last_name' => 'Obi']);
        $this->createGeneratedCvFor($seeker);

        $applicationId = $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [])
            ->assertCreated()
            ->json('data.id');

        $convRes = $this->actingAs($employer)
            ->postJson('/api/v1/conversations', [
                'subject_type' => 'job_application',
                'subject_id' => $applicationId,
            ])
            ->assertOk()
            ->assertJsonPath('data.subject.type', 'job_application')
            ->assertJsonPath('data.subject.id', $applicationId)
            ->assertJsonPath('data.subject.title', $vacancy->title)
            ->assertJsonPath('data.other_party.name', 'Amaka O.');

        $conversationId = $convRes->json('data.id');

        // Applicant opens the same conversation and sees the company name.
        $this->actingAs($seeker)
            ->postJson('/api/v1/conversations', [
                'subject_type' => 'job_application',
                'subject_id' => $applicationId,
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $conversationId)
            ->assertJsonPath('data.other_party.name', 'Golden Loaf Bakery');

        // Unrelated user cannot open a conversation on someone else's application.
        $stranger = User::factory()->create();
        $this->actingAs($stranger)
            ->postJson('/api/v1/conversations', [
                'subject_type' => 'job_application',
                'subject_id' => $applicationId,
            ])
            ->assertNotFound();
    }

    public function test_staff_can_view_applications_read_only_on_vacancy_in_filament(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $moderator = Admin::create(['name' => 'Moderator', 'email' => 'mod@whyme.test', 'password' => 'password']);
        $moderator->assignRole('moderator');

        $employer = User::factory()->create();
        $vacancy = $this->publishedVacancy($employer);

        $seeker = User::factory()->create();
        $this->createGeneratedCvFor($seeker);

        $applicationId = $this->actingAs($seeker)
            ->postJson("/api/v1/jobs/{$vacancy->id}/apply", [])
            ->assertCreated()
            ->json('data.id');

        $application = Application::findOrFail($applicationId);

        $this->actingAs($moderator, 'admin');

        Livewire::test(ApplicationsRelationManager::class, [
            'ownerRecord' => $vacancy,
            'pageClass' => ViewVacancy::class,
        ])->assertCanSeeTableRecords([$application]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function publishedVacancy(User $employer, array $attributes = []): Vacancy
    {
        UserCapability::firstOrCreate(
            ['user_id' => $employer->id, 'capability' => Capability::Employer],
            ['status' => 'active', 'verification_state' => 'unverified', 'activated_at' => now()],
        );

        $category = Category::where('type', 'job')->firstOrFail();
        $vacancy = new Vacancy([
            'employer_id' => $employer->id,
            'category_id' => $category->id,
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
            'status' => VacancyStatus::Published,
            'submitted_at' => now(),
            'published_at' => now(),
            'expires_at' => now()->addDays(30),
            ...$attributes,
        ])->save();

        return $vacancy;
    }

    private function createGeneratedCvFor(User $seeker): string
    {
        $location = Location::where('slug', 'warri-south')->firstOrFail();

        $this->actingAs($seeker)
            ->putJson('/api/v1/me/seeker', [
                'location_id' => $location->id,
                'headline' => 'Bakery & Operations Supervisor',
                'bio' => 'Experienced bakery supervisor with strong hygiene and inventory management skills.',
                'skills' => ['Inventory control', 'Team supervision'],
            ])
            ->assertOk();

        return (string) $this->actingAs($seeker)
            ->postJson('/api/v1/me/cvs/generate', ['title' => 'My Bakery CV'])
            ->assertCreated()
            ->json('data.id');
    }
}
