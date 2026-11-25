<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\CapabilitiesRelationManager;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Platform\Models\AuditLog;
use Database\Seeders\StaffRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Staff verify sellers, service providers and employers on the person's page in the console
 * (Users > a person > Selling, services and hiring). It needs `verification.review` and a note
 * of what was checked, and it is audited. Releasing a seller's money depends on it (PayoutTest).
 */
class CapabilityVerificationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private UserCapability $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([StaffRolesSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->user = User::factory()->create();
        $this->vendor = $this->capability('vendor');
    }

    public function test_a_moderator_verifies_a_seller_with_a_note_and_it_is_audited(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');
        $this->manager()
            ->callTableAction('verify', $this->vendor, data: ['note' => 'Met at the shop; CAC certificate seen; ID matches the account name.'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('verified', $this->vendor->fresh()->verification_state->value);
        $audit = AuditLog::where('action', 'user.capability_verified')->firstOrFail();
        $this->assertSame('vendor', $audit->new_values['capability']);
        $this->assertSame('Met at the shop; CAC certificate seen; ID matches the account name.', $audit->new_values['note']);

        // The users list shows it with a tick, and the "not verified" filter leaves them out.
        Livewire::test(ListUsers::class)
            ->filterTable('not_verified')
            ->assertCanNotSeeTableRecords([$this->user]);
    }

    public function test_verifying_needs_a_note_of_what_was_checked(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin');
        $this->manager()
            ->callTableAction('verify', $this->vendor, data: ['note' => ''])
            ->assertHasTableActionErrors(['note' => 'required']);

        $this->assertSame('unverified', $this->vendor->fresh()->verification_state->value);
    }

    public function test_verification_can_be_removed_with_a_reason(): void
    {
        $this->vendor->forceFill(['verification_state' => 'verified'])->save();

        $this->actingAs($this->staff('moderator'), 'admin');
        $this->manager()
            ->assertTableActionHidden('verify', $this->vendor)
            ->callTableAction('unverify', $this->vendor, data: ['note' => 'The shop closed; the owner can no longer be reached.'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('unverified', $this->vendor->fresh()->verification_state->value);
        $this->assertTrue(AuditLog::where('action', 'user.capability_unverified')->exists());
    }

    public function test_staff_without_verification_review_cannot_verify(): void
    {
        $this->actingAs($this->staff('support'), 'admin');
        $this->manager()->assertTableActionHidden('verify', $this->vendor);

        $this->actingAs($this->staff('finance'), 'admin');
        $this->manager()->assertTableActionHidden('verify', $this->vendor);

        $this->assertSame('unverified', $this->vendor->fresh()->verification_state->value);
    }

    public function test_job_seekers_need_no_verification(): void
    {
        $seeker = $this->capability('job_seeker');

        $this->actingAs($this->staff('moderator'), 'admin');
        $this->manager()
            ->assertTableActionHidden('verify', $seeker)
            ->assertTableActionVisible('verify', $this->vendor);
    }

    public function test_the_not_verified_filter_finds_sellers_providers_and_employers_waiting(): void
    {
        $verifiedEmployer = User::factory()->create();
        UserCapability::create(['user_id' => $verifiedEmployer->id, 'capability' => 'employer', 'status' => 'active', 'verification_state' => 'verified', 'activated_at' => now()]);
        $buyer = User::factory()->create();

        $this->actingAs($this->staff('moderator'), 'admin');
        Livewire::test(ListUsers::class)
            ->filterTable('not_verified')
            ->assertCanSeeTableRecords([$this->user])
            ->assertCanNotSeeTableRecords([$verifiedEmployer, $buyer]);
    }

    private function manager(): Testable
    {
        return Livewire::test(CapabilitiesRelationManager::class, ['ownerRecord' => $this->user, 'pageClass' => ViewUser::class]);
    }

    private function capability(string $capability): UserCapability
    {
        return UserCapability::create([
            'user_id' => $this->user->id, 'capability' => $capability, 'status' => 'active',
            'verification_state' => 'unverified', 'activated_at' => now(),
        ]);
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
