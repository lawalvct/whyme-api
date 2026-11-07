<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Models\User;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\LocalTestUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LocalTestUsersSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_never_runs_outside_the_local_environment(): void
    {
        $this->seed(LocalTestUsersSeeder::class);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_the_test_accounts_are_ready_to_use_and_reseeding_is_safe(): void
    {
        $this->app['env'] = 'local';
        $this->seed([LanguageSeeder::class, FeatureFlagSeeder::class, DraftTermsSeeder::class, LocalTestUsersSeeder::class]);
        $this->seed(LocalTestUsersSeeder::class);
        $this->assertDatabaseCount('users', 3);

        $this->postJson('/api/v1/auth/login', [
            'phone' => '08132712715',
            'password' => '12345678',
            'device' => ['id' => 'test-device-0001', 'platform' => 'android'],
        ])
            ->assertOk()
            ->assertJsonPath('data.user.first_name', 'Lawal')
            ->assertJsonPath('data.user.email', 'lawalthb@gmail.com');

        $owner = User::where('phone', '+2348132712715')->firstOrFail();
        $this->assertNotNull($owner->phone_verified_at);
        $this->assertNotNull($owner->email_verified_at);
        $this->assertTrue($owner->hasCapability(Capability::Vendor));
        $this->assertDatabaseHas('terms_acceptances', ['user_id' => $owner->id]);

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/me/listings')->assertOk();

        Sanctum::actingAs(User::where('phone', '+2348000000202')->firstOrFail());
        $this->getJson('/api/v1/me/listings')->assertForbidden()->assertJsonPath('code', 'phone_unverified');
    }
}
