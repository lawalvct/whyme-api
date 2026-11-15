<?php

namespace Tests\Feature\Jobs;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Jobs\Actions\ModerateVacancy;
use App\Modules\Jobs\Enums\EmploymentType;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\JobEntitlement;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VacancyApiTest extends TestCase
{
    use RefreshDatabase;

    private Category $jobCategory;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, FeatureFlagSeeder::class, SettingSeeder::class, TaxonomySeeder::class]);
        $this->jobCategory = Category::where('type', 'job')->firstOrFail();
        $this->location = Location::where('slug', 'warri-south')->firstOrFail();
    }

    public function test_employer_capability_is_required_to_save_company_profile_or_create_vacancy(): void
    {
        $user = $this->verifiedUser();
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/me/employer', [
            'company_name' => 'Delta Logistics Ltd',
            'location_id' => $this->location->id,
            'about' => 'Fast delivery and haulage across Delta State.',
        ], $this->idempotency())
            ->assertForbidden()
            ->assertJsonPath('code', 'capability_required');

        $this->postJson('/api/v1/me/vacancies', $this->vacancyPayload(), $this->idempotency())
            ->assertForbidden()
            ->assertJsonPath('code', 'capability_required');
    }

    public function test_employer_saves_company_profile_with_content_screening_and_version_check(): void
    {
        $employer = $this->employer();
        Sanctum::actingAs($employer);

        $this->getJson('/api/v1/me/employer')
            ->assertOk()
            ->assertJsonPath('data.profile', null)
            ->assertJsonPath('data.entitlement.free_job_available', true);

        $this->putJson('/api/v1/me/employer', [
            'company_name' => 'Delta Logistics Ltd',
            'location_id' => $this->location->id,
            'about' => 'Call 08031234567 directly for jobs.',
        ], $this->idempotency())
            ->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked')
            ->assertJsonStructure(['fields' => ['about']]);

        $saved = $this->putJson('/api/v1/me/employer', [
            'company_name' => 'Delta Logistics Ltd',
            'location_id' => $this->location->id,
            'about' => 'Reliable logistics and warehouse operations in Warri and Effurun.',
        ], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.profile.company_name', 'Delta Logistics Ltd')
            ->assertJsonPath('data.profile.version', 1);

        $this->putJson('/api/v1/me/employer', [
            'company_name' => 'Delta Logistics Group',
            'location_id' => $this->location->id,
            'about' => 'Updated company summary for applicants in Warri.',
            'version' => 1,
        ], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.profile.company_name', 'Delta Logistics Group')
            ->assertJsonPath('data.profile.version', 2);

        $this->putJson('/api/v1/me/employer', [
            'company_name' => 'Stale Edit',
            'location_id' => $this->location->id,
            'version' => 1,
        ], $this->idempotency())
            ->assertStatus(409)
            ->assertJsonPath('code', 'conflict');
    }

    public function test_draft_creation_is_idempotent_by_client_id_and_does_not_consume_free_job(): void
    {
        $employer = $this->employer();
        Sanctum::actingAs($employer);

        $clientId = (string) Str::uuid();
        $first = $this->postJson('/api/v1/me/vacancies', $this->vacancyPayload(['client_id' => $clientId]), $this->idempotency())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.employment_type', 'full_time');

        $second = $this->postJson('/api/v1/me/vacancies', $this->vacancyPayload(['client_id' => $clientId]), $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertDatabaseCount('vacancies', 1);
        $this->assertDatabaseCount('job_entitlements', 0);
    }

    public function test_first_free_job_is_consumed_on_publication_and_preserved_after_delete_or_close(): void
    {
        $employer = $this->employer();
        $moderator = Admin::create(['name' => 'Mod', 'email' => 'mod@whyme.test', 'password' => 'password']);
        Sanctum::actingAs($employer);

        // Creating and deleting a draft before publication keeps the free-first-job entitlement available.
        $draft = $this->postJson('/api/v1/me/vacancies', $this->vacancyPayload(['title' => 'Draft Cashier']), $this->idempotency())
            ->assertCreated()
            ->json('data');

        $this->deleteJson("/api/v1/me/vacancies/{$draft['id']}", [], $this->idempotency())
            ->assertNoContent();

        $this->assertDatabaseCount('job_entitlements', 0);

        // Creating, submitting and approving the first vacancy consumes the free-first-job entitlement for 30 days.
        $vacancyData = $this->postJson('/api/v1/me/vacancies', $this->vacancyPayload([
            'title' => 'Store Supervisor',
            'employment_type' => EmploymentType::Contract->value,
        ]), $this->idempotency())
            ->assertCreated()
            ->json('data');

        $submitted = $this->postJson("/api/v1/me/vacancies/{$vacancyData['id']}/submit", [
            'version' => $vacancyData['version'],
        ], $this->idempotency())
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_review')
            ->json('data');

        // Still not consumed while waiting for moderator review, but a second vacancy cannot take the same free slot.
        $this->assertDatabaseCount('job_entitlements', 0);

        $secondDraft = $this->postJson('/api/v1/me/vacancies', $this->vacancyPayload(['title' => 'Second Role']), $this->idempotency())
            ->assertCreated()
            ->json('data');

        $this->postJson("/api/v1/me/vacancies/{$secondDraft['id']}/submit", [
            'version' => $secondDraft['version'],
        ], $this->idempotency())
            ->assertStatus(422)
            ->assertJsonPath('code', 'job_entitlement_required');

        // Moderator approves the first vacancy -> entitlement is consumed and expires in 30 days.
        $vacancy = Vacancy::findOrFail($vacancyData['id']);
        app(ModerateVacancy::class)->approve($vacancy, $moderator);

        $vacancy->refresh();
        $this->assertSame(VacancyStatus::Published, $vacancy->status);
        $this->assertNotNull($vacancy->published_at);
        $this->assertNotNull($vacancy->expires_at);
        $this->assertDatabaseHas('job_entitlements', [
            'employer_id' => $employer->id,
            'kind' => JobEntitlement::KIND_FREE_FIRST,
            'vacancy_id' => $vacancy->id,
            'term_days' => 30,
        ]);

        // Deleting the published vacancy does not reset the consumed free-first-job entitlement (JOB06, AT12).
        $this->deleteJson("/api/v1/me/vacancies/{$vacancy->id}", [], $this->idempotency())
            ->assertNoContent();

        $this->assertDatabaseHas('job_entitlements', [
            'employer_id' => $employer->id,
            'kind' => JobEntitlement::KIND_FREE_FIRST,
        ]);

        $this->postJson("/api/v1/me/vacancies/{$secondDraft['id']}/submit", [
            'version' => $secondDraft['version'],
        ], $this->idempotency())
            ->assertStatus(422)
            ->assertJsonPath('code', 'job_entitlement_required');
    }

    public function test_public_discovery_lists_only_open_published_vacancies_and_supports_filters_and_slug_redirect(): void
    {
        $employer = $this->employer();
        $moderator = Admin::create(['name' => 'Mod', 'email' => 'mod2@whyme.test', 'password' => 'password']);
        Sanctum::actingAs($employer);

        $created = $this->postJson('/api/v1/me/vacancies', $this->vacancyPayload([
            'title' => 'Electrical Apprentice',
            'company_name' => 'Warri Power Works',
            'employment_type' => EmploymentType::Apprenticeship->value,
            'salary_min_kobo' => 5_000_000,
            'salary_max_kobo' => 8_000_000,
        ]), $this->idempotency())->assertCreated()->json('data');

        $this->postJson("/api/v1/me/vacancies/{$created['id']}/submit", ['version' => $created['version']], $this->idempotency())->assertOk();

        // Not visible before moderator approval.
        $this->getJson('/api/v1/jobs')->assertOk()->assertJsonCount(0, 'data');

        $vacancy = Vacancy::findOrFail($created['id']);
        app(ModerateVacancy::class)->approve($vacancy, $moderator);

        // Visible in public browse & keyword search.
        $this->getJson('/api/v1/jobs?employment_type=apprenticeship&q=Electrical')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'electrical-apprentice')
            ->assertJsonPath('data.0.is_open', true);

        // Renaming title updates slug and keeps old slug resolving to the same vacancy.
        $oldSlug = $vacancy->slug;
        $this->patchJson("/api/v1/me/vacancies/{$vacancy->id}", [
            'version' => $vacancy->fresh()->version,
            'title' => 'Junior Electrical Technician',
        ], $this->idempotency())->assertOk();

        app(ModerateVacancy::class)->approve($vacancy->fresh(), $moderator);

        $this->getJson("/api/v1/jobs/{$oldSlug}")
            ->assertOk()
            ->assertJsonPath('data.slug', 'junior-electrical-technician');

        // Expired jobs disappear from active discovery (JOB06).
        $vacancy->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->getJson('/api/v1/jobs')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/jobs/{$vacancy->slug}")
            ->assertOk()
            ->assertJsonPath('data.is_open', false);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function vacancyPayload(array $overrides = []): array
    {
        return [
            'category_id' => $this->jobCategory->id,
            'location_id' => $this->location->id,
            'title' => 'Sales Representative',
            'company_name' => 'Delta Retail Hub',
            'employment_type' => EmploymentType::FullTime->value,
            'description' => 'Assist walk-in customers, manage stock shelves and record daily sales accurately.',
            'requirements' => 'SSCE or OND, good communication skills and punctuality.',
            'experience' => '1–2 years in retail',
            'salary_min_kobo' => 7_000_000,
            'salary_max_kobo' => 10_000_000,
            'deadline_at' => now()->addDays(14)->toIso8601String(),
            ...$overrides,
        ];
    }

    private function verifiedUser(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user->fresh();
    }

    private function employer(): User
    {
        $user = $this->verifiedUser();
        UserCapability::create([
            'user_id' => $user->id,
            'capability' => Capability::Employer,
            'status' => 'active',
            'verification_state' => 'unverified',
            'activated_at' => now(),
        ]);

        return $user->fresh();
    }

    /**
     * @return array<string, string>
     */
    private function idempotency(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid()];
    }
}
