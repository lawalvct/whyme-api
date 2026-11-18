<?php

namespace Tests\Feature\Notifications;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\Sms\ArraySmsGateway;
use App\Modules\Identity\Services\Sms\SmsGateway;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Notifications\Actions\SendReminders;
use App\Modules\Notifications\Events\NotificationCreated;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Services\NotificationRules;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Platform\Services\Settings;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Notifications (NOT01, NOT02, AT52): the other side hears about each step, once, in an inbox
 * that is the record; optional categories can be turned off but money notices can't; texts go
 * only for essential notices and only when WHY ME switches them on.
 */
class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $buyer;

    private Listing $listing;

    private ArraySmsGateway $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, DraftTermsSeeder::class, SettingSeeder::class]);
        Event::fake([OrderUpdated::class, NotificationCreated::class]);
        $this->sms = new ArraySmsGateway;
        $this->app->instance(SmsGateway::class, $this->sms);

        $this->seller = User::factory()->create();
        $this->buyer = User::factory()->create();
        $this->listing = new Listing([
            'seller_id' => $this->seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => 'Tecno Spark 20', 'description' => 'Brand new, sealed box.', 'price_kobo' => 1_450_000, 'fulfilment' => ['pickup'],
        ]);
        $this->listing->status = 'published';
        $this->listing->published_at = now();
        $this->listing->save();
    }

    public function test_a_verified_payment_tells_the_seller_and_the_buyer_once_even_when_replayed(): void
    {
        $order = $this->order();
        $order->logEvent('funds', 'awaiting_collection', 'held', 'system');

        $this->assertSame(['order_paid_seller'], $this->types($this->seller));
        $this->assertSame(['order_paid_buyer'], $this->types($this->buyer));
        Event::assertDispatched(NotificationCreated::class, 2);

        // The same history row handled again (a retried webhook, a re-run listener) changes nothing (AT52).
        app(NotificationRules::class)->orderEvent(OrderEvent::where('order_id', $order->id)->firstOrFail());
        $this->assertSame(1, UserNotification::where('user_id', $this->seller->id)->count());

        Sanctum::actingAs($this->seller);
        $this->getJson('/api/v1/me/notifications')->assertOk()
            ->assertJsonPath('data.0.type', 'order_paid_seller')
            ->assertJsonPath('data.0.title', "New paid order {$order->number}")
            ->assertJsonPath('data.0.link', "/orders/{$order->id}")
            ->assertJsonPath('data.0.category', 'money')
            ->assertJsonPath('data.0.read_at', null);
    }

    public function test_each_fulfilment_step_reaches_the_other_side(): void
    {
        $order = $this->order(['fulfilment_state' => 'paid']);

        Sanctum::actingAs($this->seller);
        $this->act($order, 'accept', 1)->assertOk();
        $this->act($order, 'dispatch', 2)->assertOk();
        $this->act($order, 'complete', 3)->assertOk();
        Sanctum::actingAs($this->buyer);
        $this->act($order, 'confirm', 4)->assertOk();

        $this->assertSame(['order_accepted', 'order_dispatched', 'order_delivered'], $this->types($this->buyer));
        $this->assertSame(['order_confirmed'], $this->types($this->seller));

        $delivered = UserNotification::where('user_id', $this->buyer->id)->where('type', 'order_delivered')->firstOrFail();
        $this->assertStringContainsString('by '.now()->addDays(3)->timezone('Africa/Lagos')->format('j M Y'), $delivered->body());
    }

    public function test_a_rolled_back_action_notifies_nobody(): void
    {
        $order = $this->order();
        try {
            DB::transaction(function () use ($order) {
                $order->logEvent('funds', 'awaiting_collection', 'held', 'system');
                throw new RuntimeException('payment check failed half-way');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, UserNotification::count());
    }

    public function test_the_inbox_counts_and_marks_read_only_its_owners_notifications(): void
    {
        $order = $this->order(['fulfilment_state' => 'paid']);
        $order->logEvent('funds', 'awaiting_collection', 'held', 'system');
        $order->logEvent('fulfilment', 'paid', 'accepted', 'seller', $this->seller->id);
        $order->logEvent('fulfilment', 'accepted', 'dispatched', 'seller', $this->seller->id);

        Sanctum::actingAs($this->buyer);
        $this->getJson('/api/v1/me/notifications/unread')->assertOk()->assertJsonPath('data.count', 3);
        $first = $this->getJson('/api/v1/me/notifications')->json('data.0.id');
        $this->postJson("/api/v1/me/notifications/{$first}/read")->assertOk()->assertJsonPath('data.read_at', fn ($v) => is_string($v));
        $this->getJson('/api/v1/me/notifications/unread')->assertJsonPath('data.count', 2);

        // Someone else's notification is not found.
        Sanctum::actingAs($this->seller);
        $this->postJson("/api/v1/me/notifications/{$first}/read")->assertNotFound();

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/v1/me/notifications/read-all')->assertOk();
        $this->getJson('/api/v1/me/notifications/unread')->assertJsonPath('data.count', 0);
    }

    public function test_optional_categories_can_be_turned_off_but_money_notices_cannot(): void
    {
        Sanctum::actingAs($this->seller);
        $this->getJson('/api/v1/me/notification-preferences')->assertOk()
            ->assertJsonPath('data.listings', true)
            ->assertJsonPath('data.sms_available', false);
        $this->putJson('/api/v1/me/notification-preferences', ['listings' => false, 'money' => false])->assertOk()
            ->assertJsonPath('data.listings', false)
            ->assertJsonMissingPath('data.money');

        // A moderator approves a listing: the seller asked not to hear about listings.
        $this->listing->forceFill(['status' => 'pending_review'])->save();
        $this->listing->forceFill(['status' => 'published', 'version' => 2])->save();
        $this->assertSame([], $this->types($this->seller));

        // Money is always on.
        $this->order()->logEvent('funds', 'awaiting_collection', 'held', 'system');
        $this->assertSame(['order_paid_seller'], $this->types($this->seller));
    }

    public function test_a_moderators_decision_on_a_listing_reaches_the_seller(): void
    {
        $this->listing->forceFill(['status' => 'pending_review'])->save();
        $this->listing->forceFill(['status' => 'rejected', 'status_reason' => 'Photos show a phone number.', 'version' => 2])->save();

        $notice = UserNotification::where('user_id', $this->seller->id)->firstOrFail();
        $this->assertSame('listing_rejected', $notice->type->value);
        $this->assertSame('Tecno Spark 20 was not approved: Photos show a phone number.', $notice->body());
        $this->assertSame("/sell/listings/{$this->listing->id}", $notice->link);
    }

    public function test_texts_go_only_for_essential_notices_when_whyme_switches_them_on_and_only_once(): void
    {
        $this->order()->logEvent('funds', 'awaiting_collection', 'held', 'system');
        $this->assertSame([], $this->sms->sent, 'Texts are off until the super-admin turns them on.');

        app(Settings::class)->set('notifications.sms_enabled', true);
        $order = $this->order();
        $order->logEvent('funds', 'awaiting_collection', 'held', 'system');

        $this->assertCount(1, $this->sms->sent, 'The seller is texted; the buyer\'s receipt is in-app only.');
        $this->assertSame($this->seller->phone, $this->sms->sent[0]['to']);
        $this->assertStringContainsString($order->number, $this->sms->sent[0]['message']);
        $this->assertNotNull(UserNotification::where('user_id', $this->seller->id)->latest('created_at')->latest('id')->firstOrFail()->sms_sent_at);

        // A person can turn texts off.
        Sanctum::actingAs($this->seller);
        $this->putJson('/api/v1/me/notification-preferences', ['sms' => false])->assertOk();
        $this->order()->logEvent('funds', 'awaiting_collection', 'held', 'system');
        $this->assertCount(1, $this->sms->sent);
    }

    public function test_reminders_go_once_before_the_confirmation_deadline_and_before_pro_ends(): void
    {
        $due = $this->order(['fulfilment_state' => 'completion_submitted', 'confirm_due_at' => now()->addHours(10)]);
        $later = $this->order(['fulfilment_state' => 'completion_submitted', 'confirm_due_at' => now()->addDays(2)]);
        Subscription::create([
            'user_id' => $this->seller->id, 'plan' => 'vendor_pro', 'status' => 'active', 'term_days' => 30,
            'starts_at' => now()->subDays(28), 'ends_at' => now()->addDays(2),
        ]);

        $this->assertSame(2, app(SendReminders::class)->handle());
        $this->assertSame(0, app(SendReminders::class)->handle(), 'Running it again reminds nobody twice.');

        $this->assertSame(['order_confirm_reminder'], $this->types($this->buyer));
        $this->assertSame(1, UserNotification::where('event_key', 'like', "order:{$due->id}:%")->count());
        $this->assertSame(0, UserNotification::where('event_key', 'like', "order:{$later->id}:%")->count());
        $this->assertSame(['plan_ending'], $this->types($this->seller));
        $this->artisan('whyme:notifications-remind')->expectsOutput('0 reminder(s) sent.')->assertSuccessful();
    }

    /** @return list<string> types for this person, oldest first */
    private function types(User $user): array
    {
        return UserNotification::where('user_id', $user->id)->orderBy('created_at')->orderBy('id')->get()->map(fn ($n) => $n->type->value)->all();
    }

    private function act(Order $order, string $action, int $version): TestResponse
    {
        return $this->postJson("/api/v1/orders/{$order->id}/$action", ['version' => $version]);
    }

    /** @param array<string, mixed> $overrides */
    private function order(array $overrides = []): Order
    {
        $order = new Order;
        $order->forceFill($overrides + [
            'number' => 'WM-'.strtoupper(substr(md5(uniqid()), 0, 8)),
            'buyer_id' => $this->buyer->id,
            'seller_id' => $this->seller->id,
            'listing_id' => $this->listing->id,
            'kind' => 'product',
            'title' => $this->listing->title,
            'snapshot' => ['seller_name' => 'Ada Phones'],
            'quantity' => 1,
            'unit_price_kobo' => 1_450_000,
            'subtotal_kobo' => 1_450_000,
            'total_kobo' => 1_450_000,
            'fulfilment_method' => 'pickup',
            'terms_version_id' => TermsVersion::where('type', 'buyer')->value('id'),
            'fulfilment_state' => 'awaiting_payment',
            'funds_state' => 'held',
            'paid_at' => now(),
        ])->save();

        return $order;
    }
}
