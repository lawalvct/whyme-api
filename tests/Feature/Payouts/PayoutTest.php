<?php

namespace Tests\Feature\Payouts;

use App\Filament\Pages\Funding;
use App\Filament\Resources\ReleaseQueue\Pages\ListReleases;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\CapabilitiesRelationManager;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Identity\Services\Sms\ArraySmsGateway;
use App\Modules\Identity\Services\Sms\SmsGateway;
use App\Modules\Ledger\Actions\PostTransaction;
use App\Modules\Ledger\Actions\RecordTopUp;
use App\Modules\Ledger\Models\LedgerEntry;
use App\Modules\Ledger\Services\Balances;
use App\Modules\Ledger\Services\FundingCover;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payouts\Actions\ApproveRelease;
use App\Modules\Payouts\Actions\RetryPayout;
use App\Modules\Payouts\Listeners\WithdrawStaleRequest;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Payouts\Services\ReleaseChecks;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Platform\Services\Settings;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Seller bank accounts, the release queue and payouts through Paystack (FIN03–FIN06,
 * STA02–STA04, docs/01 §8.3, §8.6).
 */
class PayoutTest extends TestCase
{
    use RefreshDatabase;

    private const TOTAL = 1_450_000;

    private User $seller;

    private User $buyer;

    private Listing $listing;

    private Admin $finance;

    private ArraySmsGateway $sms;

    /** What the faked Paystack says. */
    private string $transferStatus = 'success';

    private string $verifyStatus = 'success';

    private int $balance = 100_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, DraftTermsSeeder::class, StaffRolesSeeder::class, FeatureFlagSeeder::class, SettingSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Event::fake([OrderUpdated::class]);
        config(['whyme.otp.bypass_code' => '000000']);
        $this->sms = new ArraySmsGateway;
        $this->app->instance(SmsGateway::class, $this->sms);
        app(Settings::class)->set('payouts.require_verified_seller', true);

        $this->seller = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Okafor']);
        UserCapability::create([
            'user_id' => $this->seller->id, 'capability' => 'vendor', 'status' => 'active',
            'verification_state' => 'verified', 'activated_at' => now(),
        ]);
        $this->buyer = User::factory()->create(['first_name' => 'Bisi', 'last_name' => 'Bello']);
        $this->finance = $this->staff('finance');
        $this->listing = new Listing([
            'seller_id' => $this->seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => 'Tecno Spark 20', 'description' => 'Brand new, sealed box.', 'price_kobo' => self::TOTAL, 'fulfilment' => ['pickup'],
        ]);
        $this->listing->status = 'published';
        $this->listing->published_at = now();
        $this->listing->save();

        Http::preventStrayRequests();
        Http::fake([
            'api.paystack.co/bank/resolve*' => fn (HttpRequest $r) => $r['account_number'] === '0000000000'
                ? Http::response(['status' => false, 'message' => 'Could not resolve account name.'], 422)
                : Http::response(['status' => true, 'data' => ['account_number' => $r['account_number'], 'account_name' => 'ADA OKAFOR', 'bank_id' => 9]]),
            'api.paystack.co/bank*' => Http::response(['status' => true, 'data' => [
                ['name' => 'Access Bank', 'code' => '044', 'active' => true],
                ['name' => 'Guaranty Trust Bank', 'code' => '058', 'active' => true],
            ]]),
            'api.paystack.co/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_test123']]),
            'api.paystack.co/balance' => fn () => Http::response(['status' => true, 'data' => [['currency' => 'NGN', 'balance' => $this->balance]]]),
            'api.paystack.co/transfer/verify/*' => fn (HttpRequest $r) => Http::response(['status' => true, 'data' => [
                'reference' => basename($r->url()), 'status' => $this->verifyStatus, 'amount' => self::TOTAL, 'transfer_code' => 'TRF_x', 'fee_charged' => 2_500,
            ]]),
            'api.paystack.co/transfer' => fn (HttpRequest $r) => $this->balance < $r['amount']
                ? Http::response(['status' => false, 'message' => 'Your balance is not enough to fulfil this request'], 400)
                : Http::response(['status' => true, 'data' => [
                    'reference' => $r['reference'], 'status' => $this->transferStatus, 'amount' => $r['amount'], 'transfer_code' => 'TRF_x', 'fee_charged' => 2_500,
                ]]),
        ]);
    }

    public function test_a_seller_adds_a_bank_account_with_a_code_and_the_banks_own_name(): void
    {
        Sanctum::actingAs($this->seller);

        $this->getJson('/api/v1/banks')->assertOk()->assertJsonPath('data.0.name', 'Access Bank');
        $this->postJson('/api/v1/me/payout-account/lookup', ['bank_code' => '058', 'account_number' => '0123456789'])
            ->assertOk()->assertJsonPath('data.account_name', 'ADA OKAFOR');
        $this->postJson('/api/v1/me/payout-account/lookup', ['bank_code' => '058', 'account_number' => '0000000000'])
            ->assertUnprocessable()->assertJsonPath('code', 'bank_account_not_found');

        $this->postJson('/api/v1/me/payout-account/code')->assertOk()->assertJsonPath('data.channel', 'sms');
        // With live payment keys the temporary bypass code never works for bank details.
        config(['whyme.payments.paystack.secret_key' => 'sk_live_phpunit']);
        $this->putJson('/api/v1/me/payout-account', ['bank_code' => '058', 'account_number' => '0123456789', 'code' => '000000'])
            ->assertUnprocessable()->assertJsonPath('code', 'otp_invalid');
        config(['whyme.payments.paystack.secret_key' => 'sk_test_phpunit']);
        $this->putJson('/api/v1/me/payout-account', ['bank_code' => '058', 'account_number' => '0123456789', 'code' => $this->sms->lastCodeFor($this->seller->phone)])
            ->assertOk()
            ->assertJsonPath('data.bank_name', 'Guaranty Trust Bank')
            ->assertJsonPath('data.account_last4', '6789')
            ->assertJsonPath('data.account_name', 'ADA OKAFOR')
            ->assertJsonPath('data.payouts_allowed_from', null)
            ->assertJsonMissingPath('data.account_number');

        $this->assertSame('0123456789', PayoutAccount::first()->account_number);
        $this->assertStringNotContainsString('0123456789', (string) PayoutAccount::query()->toBase()->value('account_number'), 'Stored encrypted.');
        $this->assertStringContainsString('payouts was just changed', end($this->sms->sent)['message']);
        $this->assertTrue(AuditLog::where('action', 'payout_account.added')->exists());

        // Changing it starts the cooling-off period before the next payout.
        $this->travel(2)->minutes(); // past the resend wait for codes
        $this->postJson('/api/v1/me/payout-account/code')->assertOk();
        $this->putJson('/api/v1/me/payout-account', ['bank_code' => '044', 'account_number' => '1234567890', 'code' => $this->sms->lastCodeFor($this->seller->phone)])
            ->assertOk()
            ->assertJsonPath('data.bank_name', 'Access Bank')
            ->assertJsonPath('data.payouts_allowed_from', fn ($v) => is_string($v));
    }

    public function test_the_bypass_code_works_for_bank_details_only_while_payments_are_in_test_mode(): void
    {
        Sanctum::actingAs($this->seller);
        $this->postJson('/api/v1/me/payout-account/lookup', ['bank_code' => '058', 'account_number' => '0123456789'])->assertOk();

        // Test keys (phpunit.xml): no real money can move, so testers can use the fixed code.
        $this->postJson('/api/v1/me/payout-account/code')->assertOk();
        $this->putJson('/api/v1/me/payout-account', ['bank_code' => '058', 'account_number' => '0123456789', 'code' => '000000'])
            ->assertOk()->assertJsonPath('data.account_last4', '6789');

        // In production it never works, whatever the keys.
        $this->app['env'] = 'production';
        $this->travel(2)->minutes(); // past the resend wait for codes
        $this->postJson('/api/v1/me/payout-account/code')->assertOk();
        $this->putJson('/api/v1/me/payout-account', ['bank_code' => '044', 'account_number' => '1234567890', 'code' => '000000'])
            ->assertUnprocessable()->assertJsonPath('code', 'otp_invalid');
    }

    public function test_only_sellers_have_a_payout_account(): void
    {
        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/v1/me/payout-account/lookup', ['bank_code' => '058', 'account_number' => '0123456789'])
            ->assertForbidden()->assertJsonPath('code', 'capability_required');
    }

    public function test_an_approved_release_is_paid_by_transfer_and_the_ledger_follows(): void
    {
        $order = $this->releasableOrder();
        $this->account();

        $payout = app(ApproveRelease::class)->approve($order, $this->finance);

        $payout->refresh();
        $this->assertSame('succeeded', $payout->state->value);
        $this->assertSame(2_500, $payout->fees_kobo);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transfer') && $r['reference'] === $payout->id && $r['amount'] === self::TOTAL && $r['recipient'] === 'RCP_test123');
        $this->assertSame(['paystack' => 'RCP_test123'], PayoutAccount::first()->recipients);

        $order->refresh();
        $this->assertSame('released', $order->funds_state->value);
        $balances = app(Balances::class);
        $this->assertSame(0, $balances->held($order->id));
        $this->assertSame(0, $balances->balance(Accounts::vendorPayable($this->seller->id)));
        $this->assertSame(2_500, $balances->balance(Accounts::TRANSFER_FEES));
        $this->assertSame(0, (int) LedgerEntry::sum('amount_kobo'));
        $this->assertTrue(AuditLog::where('action', 'release.approved')->exists());

        Sanctum::actingAs($this->seller);
        $this->getJson('/api/v1/me/earnings')->assertOk()
            ->assertJsonPath('data.totals.paid_kobo', self::TOTAL)
            ->assertJsonPath('data.totals.awaiting_release_kobo', 0)
            ->assertJsonPath('data.payouts.0.paid', true)
            ->assertJsonPath('data.payouts.0.account_last4', '6789');

        // Approving again does nothing more.
        $this->assertRefused(fn () => app(ApproveRelease::class)->approve($order->fresh(), $this->finance), 'payout_exists');
    }

    public function test_commission_stays_with_whyme_and_is_scaled_down_after_a_partial_refund(): void
    {
        $order = $this->releasableOrder();
        $order->forceFill(['commission_kobo' => 72_500])->save(); // 5% of ₦14,500, fixed when it was placed
        $this->account();

        $payout = app(ApproveRelease::class)->approve($order, $this->finance)->fresh();

        $this->assertSame(self::TOTAL - 72_500, $payout->amount_kobo);
        $this->assertSame(72_500, $payout->commission_kobo);
        $this->assertSame(-72_500, app(Balances::class)->balance(Accounts::COMMISSION_REVENUE));
        $this->assertSame(0, (int) LedgerEntry::sum('amount_kobo'));

        // Half refunded to the buyer: commission is charged only on the half the seller keeps.
        $this->assertSame(36_250, ReleaseChecks::commissionOn(72_500, self::TOTAL, self::TOTAL / 2));
        $this->assertSame(0, ReleaseChecks::commissionOn(72_500, self::TOTAL, 0));
    }

    public function test_a_moderator_verifying_the_seller_in_the_console_unblocks_their_release(): void
    {
        $order = $this->releasableOrder();
        $this->account();
        $capability = UserCapability::where('user_id', $this->seller->id)->firstOrFail();
        $capability->forceFill(['verification_state' => 'unverified'])->save();
        $this->assertContains('seller_not_verified', app(ReleaseChecks::class)->failures($order->fresh()));

        $this->actingAs($this->staff('moderator'), 'admin');
        Livewire::test(CapabilitiesRelationManager::class, ['ownerRecord' => $this->seller, 'pageClass' => ViewUser::class])
            ->callTableAction('verify', $capability, data: ['note' => 'Met at the shop; ID matches the account name.'])
            ->assertHasNoTableActionErrors();

        $this->assertNotContains('seller_not_verified', app(ReleaseChecks::class)->failures($order->fresh()));
    }

    public function test_the_checks_stop_a_release_that_shouldnt_happen(): void
    {
        $order = $this->releasableOrder();
        $this->assertRefused(fn () => app(ApproveRelease::class)->approve($order, $this->finance), 'release_blocked', 'no_payout_account');

        $this->account();
        UserCapability::where('user_id', $this->seller->id)->update(['verification_state' => 'pending']);
        $this->assertRefused(fn () => app(ApproveRelease::class)->approve($order, $this->finance), 'release_blocked', 'seller_not_verified');
        UserCapability::where('user_id', $this->seller->id)->update(['verification_state' => 'verified']);

        // A dispute opened a moment ago wins (STA04).
        $dispute = new Dispute;
        $dispute->forceFill(['order_id' => $order->id, 'opened_by' => $this->buyer->id, 'category' => 'quality', 'description' => 'Screen cracked on arrival.', 'amount_kobo' => self::TOTAL, 'active_order_id' => $order->id])->save();
        $this->assertRefused(fn () => app(ApproveRelease::class)->approve($order, $this->finance), 'release_blocked', 'dispute_open');
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transfer'));
        $this->assertSame(0, Payout::count());
    }

    public function test_large_releases_need_a_second_different_approver(): void
    {
        app(Settings::class)->set('payouts.second_approval_above_kobo', 1_000_000);
        $order = $this->releasableOrder();
        $this->account();

        $owner = $this->staff('super-admin');
        $payout = app(ApproveRelease::class)->approve($order, $owner);
        $this->assertSame('pending_approval', $payout->state->value);
        $this->assertSame('payout_reserved', $order->fresh()->funds_state->value);
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transfer'));

        // Finance can't give the high approval; the first approver can't give it either.
        $this->assertRefused(fn () => app(ApproveRelease::class)->approveSecond($payout, $this->finance), 'forbidden');
        $this->assertRefused(fn () => app(ApproveRelease::class)->approveSecond($payout, $owner), 'second_approver_required');

        $other = $this->staff('super-admin');
        $this->assertSame('succeeded', app(ApproveRelease::class)->approveSecond($payout, $other)->fresh()->state->value);
        $this->assertSame('released', $order->fresh()->funds_state->value);
    }

    public function test_a_short_balance_waits_for_funding_and_a_retry_never_pays_twice(): void
    {
        $order = $this->releasableOrder();
        $this->account();
        $this->balance = 100;

        $payout = app(ApproveRelease::class)->approve($order, $this->finance)->fresh();
        $this->assertSame('needs_funding', $payout->state->value);
        $this->assertSame('payout_needs_funding', $order->fresh()->attention);
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transfer'));

        $this->balance = 100_000_000;
        app(RetryPayout::class)->handle($payout, $this->finance);

        $this->assertSame('succeeded', $payout->fresh()->state->value);
        $this->assertNull($order->fresh()->attention);
        Http::assertSentCount(4); // recipient, balance (short), balance, transfer: one transfer, one recipient
        $this->assertCount(1, Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/transfer')));
    }

    public function test_a_pending_transfer_is_settled_by_webhook_and_a_reversal_restores_what_is_owed(): void
    {
        $order = $this->releasableOrder();
        $this->account();
        $this->transferStatus = 'pending';

        $payout = app(ApproveRelease::class)->approve($order, $this->finance)->fresh();
        $this->assertSame('processing', $payout->state->value);
        $this->assertSame('payout_reserved', $order->fresh()->funds_state->value);

        $this->transferWebhook('transfer.success', $payout->id);
        $this->assertSame('succeeded', $payout->fresh()->state->value);
        $this->assertSame('released', $order->fresh()->funds_state->value);

        $this->verifyStatus = 'reversed';
        $this->transferWebhook('transfer.reversed', $payout->id);
        $this->assertSame('reversed', $payout->fresh()->state->value);
        $this->assertSame('payout_reserved', $order->fresh()->funds_state->value);
        $this->assertSame('payout_reversed', $order->fresh()->attention);
        $this->assertSame(-self::TOTAL, app(Balances::class)->balance(Accounts::vendorPayable($this->seller->id)), 'Owed to the seller again.');
        $this->assertSame(0, (int) LedgerEntry::sum('amount_kobo'));
    }

    public function test_cancelling_a_release_puts_the_money_back_in_the_queue(): void
    {
        app(Settings::class)->set('payouts.second_approval_above_kobo', 1_000_000);
        $order = $this->releasableOrder();
        $this->account();
        $payout = app(ApproveRelease::class)->approve($order, $this->finance);

        app(ApproveRelease::class)->cancel($payout, $this->finance, 'Seller asked to change account first');

        $this->assertSame('cancelled', $payout->fresh()->state->value);
        $this->assertSame('release_eligible', $order->fresh()->funds_state->value);
        $this->assertSame(self::TOTAL, app(Balances::class)->held($order->id));
        // A new release can be approved later.
        app(Settings::class)->set('payouts.second_approval_above_kobo', 50_000_000);
        $this->assertSame('succeeded', app(ApproveRelease::class)->approve($order->fresh(), $this->finance)->fresh()->state->value);
    }

    public function test_the_release_queue_needs_payout_approval_and_lists_ready_orders(): void
    {
        $order = $this->releasableOrder();
        $this->account();

        $this->actingAs($this->staff('moderator'), 'admin')->get('/admin/release-queue')->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->finance, 'admin')->get('/admin/release-queue')->assertOk()->assertSee($order->number);

        Livewire::test(ListReleases::class)->assertCanSeeTableRecords([$order])->callTableAction('approve', $order);
        $this->assertSame('released', $order->fresh()->funds_state->value);
    }

    public function test_a_seller_sees_the_breakdown_requests_payout_and_staff_approval_pays_that_request(): void
    {
        $order = $this->releasableOrder();
        $order->forceFill(['commission_kobo' => 72_500])->save(); // 5%
        $other = $this->releasableOrder();
        $this->account();
        Sanctum::actingAs($this->seller);

        // Before the final button: the commission, the Paystack fees WHY ME pays, and what the seller gets.
        $this->getJson("/api/v1/orders/{$order->id}/payout")->assertOk()
            ->assertJsonPath('data.sale_kobo', self::TOTAL)
            ->assertJsonPath('data.refunded_kobo', 0)
            ->assertJsonPath('data.commission_kobo', 72_500)
            ->assertJsonPath('data.commission_bps', 500)
            ->assertJsonPath('data.processing_fee_kobo', 21_750)
            ->assertJsonPath('data.transfer_fee_kobo', 2_500)
            ->assertJsonPath('data.you_receive_kobo', self::TOTAL - 72_500)
            ->assertJsonPath('data.bank.account_last4', '6789')
            ->assertJsonPath('data.final', false)
            ->assertJsonPath('data.can_request', true)
            ->assertJsonPath('data.blockers', [])
            ->assertJsonPath('data.request', null);

        $this->postJson("/api/v1/orders/{$order->id}/payout")->assertOk()
            ->assertJsonPath('data.request.state', 'requested')
            ->assertJsonPath('data.can_request', false);
        $this->postJson("/api/v1/orders/{$order->id}/payout")->assertOk()->assertJsonPath('data.request.state', 'requested');
        $this->assertSame(1, Payout::count());
        $request = Payout::firstOrFail();
        $this->assertSame('requested', $request->state->value);
        $this->assertNull($request->approved_by);
        // Asking moves no money and reserves nothing: WHY ME staff still approve.
        $this->assertSame('release_eligible', $order->fresh()->funds_state->value);
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transfer'));
        $this->assertTrue(AuditLog::where('action', 'payout.requested')->exists());

        $this->getJson("/api/v1/orders/{$order->id}")->assertJsonPath('data.payout.state', 'requested');
        $this->getJson('/api/v1/me/earnings')
            ->assertJsonPath('data.totals.being_paid_kobo', 0)
            ->assertJsonPath('data.totals.awaiting_release_kobo', (self::TOTAL - 72_500) + self::TOTAL);

        // The buyer and strangers can't see or ask.
        Sanctum::actingAs($this->buyer);
        $this->getJson("/api/v1/orders/{$order->id}/payout")->assertNotFound();
        $this->postJson("/api/v1/orders/{$order->id}/payout")->assertNotFound();

        // Staff: the "asked to be paid" view lists only that order, and approving pays the same request.
        $this->actingAs($this->finance, 'admin');
        Livewire::test(ListReleases::class)
            ->filterTable('requested')
            ->assertCanSeeTableRecords([$order])
            ->assertCanNotSeeTableRecords([$other])
            ->callTableAction('approve', $order);

        $payout = $request->fresh();
        $this->assertSame(1, Payout::where('order_id', $order->id)->count());
        $this->assertSame('succeeded', $payout->state->value);
        $this->assertSame($this->finance->id, (int) $payout->approved_by);
        $this->assertSame(self::TOTAL - 72_500, $payout->amount_kobo);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transfer') && $r['reference'] === $payout->id && $r['amount'] === self::TOTAL - 72_500);
        $this->assertTrue(AuditLog::where('action', 'release.approved')->where('new_values->seller_requested', true)->exists());

        Sanctum::actingAs($this->seller);
        $this->getJson("/api/v1/orders/{$order->id}/payout")
            ->assertJsonPath('data.final', true)
            ->assertJsonPath('data.you_receive_kobo', self::TOTAL - 72_500)
            ->assertJsonPath('data.can_request', false);
    }

    public function test_the_release_confirmation_shows_the_breakdown(): void
    {
        $order = $this->releasableOrder();
        $order->forceFill(['commission_kobo' => 72_500])->save();
        $this->account();
        $this->actingAs($this->finance, 'admin');

        Livewire::test(ListReleases::class)
            ->mountTableAction('approve', $order)
            ->assertMountedActionModalSeeHtml(['Seller receives', '₦13,775', 'WHY ME commission (5%)', 'checkout fee ₦217.50', 'transfer fee about ₦25']);
    }

    public function test_a_request_is_refused_by_the_checks_and_goes_if_the_order_changes_or_staff_decline(): void
    {
        $order = $this->releasableOrder();
        Sanctum::actingAs($this->seller);

        $this->getJson("/api/v1/orders/{$order->id}/payout")
            ->assertJsonPath('data.can_request', false)
            ->assertJsonPath('data.blockers', ['no_payout_account'])
            ->assertJsonPath('data.bank', null);
        $this->postJson("/api/v1/orders/{$order->id}/payout")->assertStatus(409)->assertJsonPath('code', 'release_blocked');
        $this->assertSame(0, Payout::count());

        $this->account();
        $this->postJson("/api/v1/orders/{$order->id}/payout")->assertOk();

        // The buyer reports a problem: the order isn't ready any more, so the request goes.
        Event::assertListening(OrderUpdated::class, WithdrawStaleRequest::class);
        $order->forceFill(['funds_state' => 'held'])->save();
        app(WithdrawStaleRequest::class)->handle(new OrderUpdated($order->fresh()));
        $this->assertSame('cancelled', Payout::firstOrFail()->state->value);
        $this->assertSame(0, Payout::live()->count());
        $this->getJson("/api/v1/orders/{$order->id}")->assertJsonPath('data.payout', null);

        // Ready again: the seller asks again and sees the new amounts.
        $order->forceFill(['funds_state' => 'release_eligible'])->save();
        $this->postJson("/api/v1/orders/{$order->id}/payout")->assertOk()->assertJsonPath('data.request.state', 'requested');
        $request = Payout::live()->firstOrFail();

        // Staff decline it with a reason the seller sees; the money stays held for the order.
        app(ApproveRelease::class)->cancel($request, $this->finance, 'Please confirm your bank details first.');
        $this->assertSame('release_eligible', $order->fresh()->funds_state->value);
        $this->assertSame(self::TOTAL, app(Balances::class)->held($order->id));
        $this->assertTrue(AuditLog::where('action', 'payout_request.declined')->exists());
        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.payout.state', 'cancelled')
            ->assertJsonPath('data.payout.declined_reason', 'Please confirm your bank details first.');
        $this->getJson("/api/v1/orders/{$order->id}/payout")->assertJsonPath('data.can_request', true);
        // Requests that never became payouts stay out of the payout history.
        $this->getJson('/api/v1/me/earnings')->assertJsonCount(0, 'data.payouts');
    }

    public function test_releases_stop_until_whyme_tops_up_the_fees_it_pays(): void
    {
        $order = $this->releasableOrder(topUp: false);
        $this->account();

        // Paystack holds 1,450,000 less its 21,750 fee, but WHY ME owes the buyer all 1,450,000.
        $cover = app(FundingCover::class)->for('paystack');
        $this->assertSame(self::TOTAL - 21_750, $cover['at_gateway_kobo']);
        $this->assertSame(self::TOTAL, $cover['owed_buyers_kobo']);
        $this->assertSame(-21_750, $cover['cover_kobo']);
        // The fee, plus the 2,500 transfer fee this payout will cost.
        $this->assertSame(24_250, app(ReleaseChecks::class)->fundingShortfall($order));

        $this->assertRefused(fn () => app(ApproveRelease::class)->approve($order, $this->finance), 'release_blocked', 'funding_short');
        $this->assertSame(0, Payout::count());
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transfer'));

        // The seller can still ask: whether WHY ME has topped up is staff's concern.
        Sanctum::actingAs($this->seller);
        $this->getJson("/api/v1/orders/{$order->id}/payout")->assertJsonPath('data.can_request', true)->assertJsonPath('data.blockers', []);

        // Only senior finance records a top-up, once per reference.
        $this->assertRefused(fn () => app(RecordTopUp::class)->handle('paystack', 24_250, 'GTB-7781', null, $this->finance), 'forbidden');
        $senior = $this->staff('finance');
        $senior->givePermissionTo('payouts.approve_high');
        app(RecordTopUp::class)->handle('paystack', 24_250, 'GTB-7781', 'Fees for November', $senior);
        $this->assertRefused(fn () => app(RecordTopUp::class)->handle('paystack', 24_250, 'gtb-7781', null, $senior), 'top_up_exists');
        $this->assertTrue(AuditLog::where('action', 'funding.top_up')->where('actor_id', (string) $senior->id)->exists());

        $this->assertSame('succeeded', app(ApproveRelease::class)->approve($order, $this->finance)->fresh()->state->value);
        // Paid in full from WHY ME's own money, and nothing left over or missing.
        $this->assertSame(0, app(FundingCover::class)->for('paystack')['cover_kobo']);
        $this->assertSame(0, (int) LedgerEntry::sum('amount_kobo'));
    }

    public function test_finance_sees_the_shortfall_and_only_senior_finance_records_top_ups(): void
    {
        $this->releasableOrder(topUp: false);

        $this->actingAs($this->finance, 'admin')->get('/admin/funding')->assertOk()->assertSee('Shortfall');
        Livewire::test(Funding::class)->assertActionHidden('topUp');
        $this->flushSession();
        $this->actingAs($this->staff('moderator'), 'admin')->get('/admin/funding')->assertForbidden();
        $this->flushSession();

        $senior = $this->staff('finance');
        $senior->givePermissionTo('payouts.approve_high');
        $this->actingAs($senior, 'admin');
        Livewire::test(Funding::class)
            ->callAction('topUp', data: ['gateway' => 'paystack', 'amount_naira' => 500, 'reference' => 'TRF-0001', 'note' => 'November fees'])
            ->assertHasNoActionErrors();
        $this->assertSame(50_000, app(FundingCover::class)->for('paystack')['top_ups_kobo']);
        $this->assertSame(50_000 - 21_750, app(FundingCover::class)->for('paystack')['cover_kobo']);
    }

    public function test_splitting_a_deal_into_several_orders_still_needs_a_second_approver(): void
    {
        // Per order the limit is 500,000 naira; to one seller in 24 hours, 20,000 naira.
        app(Settings::class)->set('payouts.daily_second_approval_above_kobo', 2_000_000);
        $first = $this->releasableOrder();
        $second = $this->releasableOrder();
        $this->account();

        $this->assertSame('succeeded', app(ApproveRelease::class)->approve($first, $this->finance)->fresh()->state->value);
        // 14,500 + 14,500 naira to the same seller within 24 hours: over the daily limit.
        $payout = app(ApproveRelease::class)->approve($second, $this->finance);
        $this->assertSame('pending_approval', $payout->state->value);
        $this->assertSame('daily_limit', $payout->events()->latest('id')->first()->data['second_approval']);

        $senior = $this->staff('finance');
        $senior->givePermissionTo('payouts.approve_high');
        $this->assertSame('succeeded', app(ApproveRelease::class)->approveSecond($payout, $senior)->fresh()->state->value);

        // A day later the window has moved on.
        $this->travel(25)->hours();
        $third = $this->releasableOrder();
        $this->assertSame('succeeded', app(ApproveRelease::class)->approve($third, $this->finance)->fresh()->state->value);
    }

    private function transferWebhook(string $event, string $reference): void
    {
        $body = (string) json_encode(['event' => $event, 'data' => ['id' => random_int(1, 999999), 'reference' => $reference, 'status' => 'x']]);
        $this->call('POST', '/api/webhooks/paystack', [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json', 'x-paystack-signature' => hash_hmac('sha512', $body, 'sk_test_phpunit'),
        ]), $body)->assertOk();
    }

    private function assertRefused(callable $attempt, ?string $code, ?string $check = null): void
    {
        try {
            $attempt();
            $this->fail('Expected a refusal');
        } catch (ApiException $e) {
            if ($code !== null) {
                $this->assertSame($code, $e->errorCode);
            }
            if ($check !== null) {
                $this->assertContains($check, (array) ($e->data['checks'] ?? []));
            }
        }
    }

    private function account(): PayoutAccount
    {
        $account = new PayoutAccount;
        $account->forceFill([
            'user_id' => $this->seller->id, 'bank_code' => '058', 'bank_name' => 'Guaranty Trust Bank',
            'account_number' => '0123456789', 'account_last4' => '6789', 'account_name' => 'ADA OKAFOR', 'verified_at' => now(),
        ])->save();

        return $account;
    }

    /**
     * A delivered, confirmed, paid order with the collection in the ledger. By default WHY ME
     * has also topped Paystack up by enough to cover the fees it pays on it (DEC09).
     */
    private function releasableOrder(bool $topUp = true): Order
    {
        $order = new Order;
        $order->forceFill([
            'number' => 'WM-'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
            'buyer_id' => $this->buyer->id, 'seller_id' => $this->seller->id, 'listing_id' => $this->listing->id,
            'kind' => 'product', 'title' => $this->listing->title, 'snapshot' => ['seller_name' => 'Ada Phones'],
            'quantity' => 1, 'unit_price_kobo' => self::TOTAL, 'subtotal_kobo' => self::TOTAL, 'total_kobo' => self::TOTAL,
            'fulfilment_method' => 'pickup', 'terms_version_id' => TermsVersion::where('type', 'buyer')->value('id'),
            'fulfilment_state' => 'completed', 'funds_state' => 'release_eligible', 'paid_at' => now(),
        ])->save();

        $intent = PaymentIntent::create([
            'payable_type' => 'order', 'payable_id' => $order->id, 'payer_id' => $this->buyer->id,
            'gateway' => 'paystack', 'amount_kobo' => self::TOTAL, 'currency' => 'NGN',
        ]);
        $intent->forceFill(['state' => 'succeeded', 'paid_amount_kobo' => self::TOTAL, 'fees_kobo' => 21_750, 'succeeded_at' => now()])->save();
        app(PostTransaction::class)->handle('collection', 'collection:'.$intent->id, [
            'gateway_balance:paystack' => self::TOTAL - 21_750, 'processing_fees' => 21_750, 'customer_funds_held' => -self::TOTAL,
        ], orderId: $order->id, paymentIntentId: $intent->id);
        if ($topUp) {
            app(PostTransaction::class)->handle('top_up', 'top-up:paystack:test-'.$order->id, [
                'gateway_balance:paystack' => 30_000, 'platform_funding:paystack' => -30_000,
            ]);
        }

        return $order;
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff '.$role, 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
