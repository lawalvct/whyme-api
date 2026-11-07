<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Services\Sms\SmsDeliveryFailed;
use App\Modules\Identity\Services\Sms\SmsGateway;
use App\Modules\Identity\Services\Sms\TermiiSmsGateway;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class TermiiSmsTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIG = [
        'base_url' => 'https://termii.test',
        'api_key' => 'test-key',
        'sender_id' => 'WHYME',
        'channel' => 'dnd',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LanguageSeeder::class);
        config(['whyme.sms.driver' => 'termii', 'whyme.sms.termii' => self::CONFIG]);
        $this->app->forgetInstance(SmsGateway::class);
    }

    public function test_it_sends_on_the_dnd_route_and_returns_the_message_id(): void
    {
        Http::fake(['termii.test/api/sms/send' => Http::response(['code' => 'ok', 'message_id_str' => '3017', 'message' => 'Successfully Sent'])]);

        $id = (new TermiiSmsGateway(self::CONFIG))->sendAndReturnId('+2348031234567', 'Your WHY ME code is 123456.');

        $this->assertSame('3017', $id);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://termii.test/api/sms/send'
            && $request['to'] === '2348031234567'
            && $request['from'] === 'WHYME'
            && $request['channel'] === 'dnd'
            && $request['type'] === 'plain'
            && $request['api_key'] === 'test-key');
    }

    public function test_a_refusal_is_reported_without_the_message_text(): void
    {
        Http::fake(['termii.test/*' => Http::response(['message' => 'ApplicationSenderId not found for applicationId: 1 and senderName: WHYME'], 404)]);
        Log::spy();

        try {
            (new TermiiSmsGateway(self::CONFIG))->send('+2348031234567', 'Your WHY ME code is 123456.');
            $this->fail('Expected SmsDeliveryFailed');
        } catch (SmsDeliveryFailed $e) {
            $this->assertStringContainsString('senderName: WHYME', $e->getMessage());
        }

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) {
            return $message === 'Termii refused SMS'
                && $context['to'] === '+23480******67'
                && ! str_contains(json_encode($context), '123456');
        });
        // A refusal is final: it isn't retried.
        Http::assertSentCount(1);
    }

    public function test_when_the_sms_fails_the_app_gets_a_retryable_error_and_can_ask_again_at_once(): void
    {
        Http::fakeSequence('termii.test/*')
            ->push(['message' => 'Insufficient balance'], 400)
            ->push(['code' => 'ok', 'message_id_str' => '42']);

        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'sms_unavailable')
            ->assertJsonPath('retryable', true);
        $this->assertDatabaseCount('otp_challenges', 0);

        // No resend wait, because no code was sent.
        $this->postJson('/api/v1/auth/otp', ['phone' => '0803 123 4567', 'purpose' => 'register'])->assertAccepted();
        $this->assertDatabaseCount('otp_challenges', 1);
    }

    public function test_the_setup_check_reports_a_missing_sender_id(): void
    {
        Http::fake([
            'termii.test/api/get-balance*' => Http::response(['balance' => 30, 'currency' => 'NGN', 'user' => 'Test Ltd']),
            'termii.test/api/sender-id*' => Http::response(['content' => [['sender_id' => 'Other', 'status' => 'active']]]),
        ]);

        $this->artisan('whyme:sms-check')
            ->expectsOutputToContain('valid (account "Test Ltd", balance NGN 30.00)')
            ->expectsOutputToContain('Sender ID "WHYME" is not on this Termii account')
            ->assertFailed();
    }

    public function test_the_setup_check_sends_a_test_sms_when_everything_is_ready(): void
    {
        Http::fake([
            'termii.test/api/get-balance*' => Http::response(['balance' => 500, 'currency' => 'NGN', 'user' => 'Test Ltd']),
            'termii.test/api/sender-id*' => Http::response(['content' => [['sender_id' => 'WHYME', 'status' => 'active']]]),
            'termii.test/api/sms/send' => Http::response(['code' => 'ok', 'message_id_str' => '99']),
        ]);

        $this->artisan('whyme:sms-check', ['--send' => '0803 123 4567'])
            ->expectsOutputToContain('Sender ID "WHYME": active')
            ->expectsOutputToContain('Message ID: 99')
            ->assertSuccessful();
    }
}
