<?php

namespace Tests\Feature\Jobs;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Models\Cv;
use App\Modules\Media\Services\DocumentTextExtractor;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class SeekerAndCvApiTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            LanguageSeeder::class,
            FeatureFlagSeeder::class,
            SettingSeeder::class,
            TaxonomySeeder::class,
        ]);

        Storage::fake('media_private');
        Storage::fake('media_public');

        $this->location = Location::where('slug', 'warri-south')->firstOrFail();
    }

    public function test_seeker_can_save_profile_with_default_private_visibility_and_version_conflict_detection(): void
    {
        $seeker = User::factory()->create([
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
        ]);

        $this->actingAs($seeker)
            ->getJson('/api/v1/me/seeker')
            ->assertOk()
            ->assertJsonPath('data.profile', null)
            ->assertJsonCount(0, 'data.cvs');

        $saved = $this->actingAs($seeker)
            ->putJson('/api/v1/me/seeker', [
                'location_id' => $this->location->id,
                'headline' => 'Certified Electrical & Solar Technician',
                'bio' => 'Five years wiring residential and commercial buildings across Delta State.',
                'skills' => ['Three-phase wiring', 'Hybrid inverter installation', 'Fault diagnosis'],
                'experience' => [
                    [
                        'role' => 'Senior Technician',
                        'company' => 'Delta Solar Works',
                        'period' => '2023 – Present',
                        'summary' => 'Installed and maintained 5kVA to 20kVA solar systems.',
                    ],
                ],
                'education' => [
                    [
                        'qualification' => 'National Diploma in Electrical Engineering',
                        'institution' => 'Delta State Polytechnic, Ogwashi-Uku',
                        'year' => '2021',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.discoverable', false)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.skills.0', 'Three-phase wiring')
            ->assertJsonPath('data.experience.0.company', 'Delta Solar Works')
            ->assertJsonPath('data.education.0.year', '2021');

        $this->assertTrue($seeker->fresh()->hasCapability(Capability::JobSeeker));

        // Updating with current version increments version
        $this->actingAs($seeker)
            ->putJson('/api/v1/me/seeker', [
                'version' => $saved->json('data.version'),
                'location_id' => $this->location->id,
                'headline' => 'Lead Solar & Electrical Technician',
                'bio' => 'Six years wiring residential and commercial buildings across Delta State.',
                'skills' => ['Three-phase wiring', 'Lithium battery banks'],
                'discoverable' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.discoverable', true);

        // Stale version returns 409 conflict with latest record
        $this->actingAs($seeker)
            ->putJson('/api/v1/me/seeker', [
                'version' => 1,
                'headline' => 'Stale update',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'conflict')
            ->assertJsonPath('data.version', 2);
    }

    public function test_seeker_profile_rejects_contact_details_across_all_fields(): void
    {
        $seeker = User::factory()->create();

        $this->actingAs($seeker)
            ->putJson('/api/v1/me/seeker', [
                'headline' => 'Electrician — call me on 0803 123 4567',
                'bio' => 'Reach me on ada@example.com',
                'skills' => ['Wiring', 'WhatsApp 08031234567'],
                'experience' => [
                    [
                        'role' => 'Technician',
                        'company' => 'Reach me at https://wa.me/2348031234567',
                        'period' => '2024',
                    ],
                ],
                'education' => [
                    [
                        'qualification' => 'ND Electrical',
                        'institution' => 'Email school@example.com',
                        'year' => '2022',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked')
            ->assertJsonStructure([
                'fields' => ['headline', 'bio', 'skills', 'experience', 'education'],
            ]);
    }

    public function test_cv_generator_produces_private_pdf_with_igbo_diacritics_and_without_contact_details(): void
    {
        $seeker = User::factory()->create([
            'first_name' => 'Chinedu',
            'last_name' => 'Ọkafor',
            'phone' => '+2348039998877',
            'email' => 'chinedu.private@example.com',
        ]);

        // Cannot generate before filling in seeker profile
        $this->actingAs($seeker)
            ->postJson('/api/v1/me/cvs/generate')
            ->assertStatus(422)
            ->assertJsonPath('code', 'seeker_profile_incomplete');

        $this->actingAs($seeker)
            ->putJson('/api/v1/me/seeker', [
                'location_id' => $this->location->id,
                'headline' => 'Ọkụ Eletrik & Ịrụ Ọrụ Anyanwụ',
                'bio' => 'Ọkachamara n’ịrụ ọrụ ọkụ na nrụnye ígwè ọkụ anyanwụ n’ụlọ na ụlọ ọrụ.',
                'skills' => ['Ịrụ ọrụ ọkụ', 'Solar Inverter'],
                'experience' => [
                    [
                        'role' => 'Onye Ọrụ Ọkụ',
                        'company' => 'Ọnịcha & Asaba Power',
                        'period' => '2022 – 2026',
                        'summary' => 'Arụrụ m ọrụ nrụnye ọkụ n’ọtụtụ ụlọ.',
                    ],
                ],
            ])
            ->assertOk();

        $generated = $this->actingAs($seeker)
            ->postJson('/api/v1/me/cvs/generate', [
                'title' => 'Igbo & English Electrical CV',
                'locale' => 'ig',
            ])
            ->assertCreated()
            ->assertJsonPath('data.source', 'generated')
            ->assertJsonPath('data.locale', 'ig')
            ->assertJsonPath('data.extension', 'pdf')
            ->assertJsonPath('data.is_default', true);

        $cvId = $generated->json('data.id');
        $downloadUrl = $generated->json('data.download_url');

        $cv = Cv::findOrFail($cvId);
        $this->assertTrue(Storage::disk('media_private')->exists($cv->storage_path));
        $this->assertSame([], Storage::disk('media_public')->allFiles());

        $pdfBytes = Storage::disk('media_private')->get($cv->storage_path);
        $this->assertStringStartsWith('%PDF-', $pdfBytes);

        $extractedText = app(DocumentTextExtractor::class)->extract($pdfBytes);
        $this->assertStringContainsString('Chinedu', $extractedText);
        $this->assertStringContainsString('Ọkụ', $extractedText);
        $this->assertStringContainsString('NKỌWA NKENKE', $extractedText);
        $this->assertStringNotContainsString('08039998877', $extractedText);
        $this->assertStringNotContainsString('2348039998877', $extractedText);
        $this->assertStringNotContainsString('chinedu.private@example.com', $extractedText);

        // Signed URL streams the PDF; unsigned URL is refused (AT13)
        $this->get($downloadUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->get(strtok($downloadUrl, '?'))->assertForbidden();
    }

    public function test_uploaded_pdf_and_docx_cvs_are_text_screened_on_private_disk_and_contact_details_are_blocked(): void
    {
        $seeker = User::factory()->create();

        // 1. Clean PDF upload and attach
        $cleanPdf = $this->makeFakePdf('Ada Okafor - Electrical Technician - 5 years experience in Asaba');
        $uploadRes = $this->actingAs($seeker)->post('/api/v1/uploads', [
            'purpose' => 'cv_document',
            'file' => UploadedFile::fake()->createWithContent('cv.pdf', $cleanPdf),
        ], ['Accept' => 'application/json'])->assertCreated();

        $uploadId = $uploadRes->json('data.id');

        $cvRes = $this->actingAs($seeker)
            ->postJson('/api/v1/me/cvs/upload', [
                'upload_id' => $uploadId,
                'title' => 'My Uploaded PDF CV',
            ])
            ->assertCreated()
            ->assertJsonPath('data.source', 'uploaded')
            ->assertJsonPath('data.extension', 'pdf')
            ->assertJsonPath('data.is_default', true);

        // Idempotent replay of the same upload_id returns 200 and the existing CV
        $this->actingAs($seeker)
            ->postJson('/api/v1/me/cvs/upload', [
                'upload_id' => $uploadId,
                'title' => 'My Uploaded PDF CV',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $cvRes->json('data.id'));

        // 2. Clean DOCX upload and attach
        $cleanDocx = $this->makeFakeDocx('Experienced plumber and pipe fitter in Warri and Effurun.');
        $docxUploadId = $this->actingAs($seeker)->post('/api/v1/uploads', [
            'purpose' => 'cv_document',
            'file' => UploadedFile::fake()->createWithContent('resume.docx', $cleanDocx),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $this->actingAs($seeker)
            ->postJson('/api/v1/me/cvs/upload', [
                'upload_id' => $docxUploadId,
                'title' => 'My Word CV',
            ])
            ->assertCreated()
            ->assertJsonPath('data.extension', 'docx');

        // 3. PDF containing a phone number is rejected by ContentGuard
        $blockedPdf = $this->makeFakePdf('Call me directly on 0803 123 4567 or email me at leak@example.com');
        $blockedUploadId = $this->actingAs($seeker)->post('/api/v1/uploads', [
            'purpose' => 'cv_document',
            'file' => UploadedFile::fake()->createWithContent('bad.pdf', $blockedPdf),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $this->actingAs($seeker)
            ->postJson('/api/v1/me/cvs/upload', [
                'upload_id' => $blockedUploadId,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked')
            ->assertJsonStructure(['fields' => ['upload_id']]);

        // 4. DOCX containing an email is rejected by ContentGuard
        $blockedDocx = $this->makeFakeDocx('Contact me at candidate@example.com for direct hiring.');
        $blockedDocxUploadId = $this->actingAs($seeker)->post('/api/v1/uploads', [
            'purpose' => 'cv_document',
            'file' => UploadedFile::fake()->createWithContent('bad.docx', $blockedDocx),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $this->actingAs($seeker)
            ->postJson('/api/v1/me/cvs/upload', [
                'upload_id' => $blockedDocxUploadId,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked');
    }

    public function test_seeker_can_switch_default_cv_and_delete_cv_and_cannot_modify_another_users_cv(): void
    {
        $seeker = User::factory()->create();
        $otherUser = User::factory()->create();

        $this->actingAs($seeker)->putJson('/api/v1/me/seeker', [
            'headline' => 'Accountant & Bookkeeper',
            'bio' => 'Prepared monthly management accounts for retail shops in Asaba.',
        ])->assertOk();

        $firstId = $this->actingAs($seeker)
            ->postJson('/api/v1/me/cvs/generate', ['title' => 'CV One'])
            ->assertCreated()
            ->json('data.id');

        $secondId = $this->actingAs($seeker)
            ->postJson('/api/v1/me/cvs/generate', ['title' => 'CV Two', 'is_default' => false])
            ->assertCreated()
            ->assertJsonPath('data.is_default', false)
            ->json('data.id');

        // Switch default to CV Two
        $this->actingAs($seeker)
            ->postJson("/api/v1/me/cvs/{$secondId}/default")
            ->assertOk()
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse(Cv::findOrFail($firstId)->is_default);

        // Other user cannot touch this seeker's CVs
        $this->actingAs($otherUser)
            ->postJson("/api/v1/me/cvs/{$secondId}/default")
            ->assertNotFound();

        $this->actingAs($otherUser)
            ->deleteJson("/api/v1/me/cvs/{$secondId}")
            ->assertNotFound();

        // Deleting the default CV promotes the remaining CV to default
        $this->actingAs($seeker)
            ->deleteJson("/api/v1/me/cvs/{$secondId}")
            ->assertNoContent();

        $this->assertTrue(Cv::findOrFail($firstId)->is_default);
    }

    private function makeFakePdf(string $text): string
    {
        $escaped = strtr($text, ['(' => '\\(', ')' => '\\)', '\\' => '\\\\']);

        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n2 0 obj\n<< /Length 44 >>\nstream\nBT /F1 12 Tf 72 720 Td ({$escaped}) Tj ET\nendstream\nendobj\n%%EOF";
    }

    private function makeFakeDocx(string $text): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'test_docx_');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body><w:p><w:r><w:t>'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p></w:body>'
            .'</w:document>';
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>');
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();

        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
