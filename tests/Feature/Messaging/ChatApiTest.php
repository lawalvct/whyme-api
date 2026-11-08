<?php

namespace Tests\Feature\Messaging;

use App\Filament\Resources\HeldMessages\Pages\ManageHeldMessages;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Messaging\Actions\ReviewMessage;
use App\Modules\Messaging\Events\MessageDelivered;
use App\Modules\Messaging\Models\Message;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class ChatApiTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $buyer;

    private Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, StaffRolesSeeder::class]);
        $this->seller = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Okafor']);
        UserCapability::create([
            'user_id' => $this->seller->id, 'capability' => 'vendor', 'status' => 'active',
            'verification_state' => 'unverified', 'activated_at' => now(),
        ]);
        $this->buyer = User::factory()->create(['first_name' => 'Bisi', 'last_name' => 'Bello']);
        $this->listing = $this->publishedListing('Tecno Spark 20');
    }

    public function test_message_seller_opens_one_conversation_and_both_sides_can_chat(): void
    {
        Event::fake([MessageDelivered::class]);
        Sanctum::actingAs($this->buyer);

        $id = $this->start()
            ->assertOk()
            ->assertJsonPath('data.role', 'buyer')
            ->assertJsonPath('data.subject.title', 'Tecno Spark 20')
            ->assertJsonPath('data.other_party.name', 'Ada O.')
            ->json('data.id');
        $this->assertSame($id, $this->start()->json('data.id'), 'Message seller again reopens the same conversation.');

        $sent = $this->send($id, 'Is it still available?', 'device-msg-0001')
            ->assertCreated()
            ->assertJsonPath('data.status', 'sent')
            ->assertJsonPath('data.mine', true)
            ->json('data.id');
        $this->assertSame($sent, $this->send($id, 'Is it still available?', 'device-msg-0001')->json('data.id'));
        $this->assertSame(1, Message::count());
        Event::assertDispatched(MessageDelivered::class, fn (MessageDelivered $e) => $e->recipientId === $this->seller->id);

        Sanctum::actingAs($this->seller);
        $this->getJson('/api/v1/me/conversations/unread')->assertOk()->assertJsonPath('data.count', 1);
        $this->getJson('/api/v1/me/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.role', 'seller')
            ->assertJsonPath('data.0.other_party.name', 'Bisi B.')
            ->assertJsonPath('data.0.unread_count', 1)
            ->assertJsonPath('data.0.last_message.body', 'Is it still available?')
            ->assertJsonMissingPath('data.0.other_party.phone');
        $this->getJson("/api/v1/conversations/{$id}/messages")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.mine', false)
            ->assertJsonPath('data.0.client_id', null);
        $this->postJson("/api/v1/conversations/{$id}/read")->assertNoContent();
        $this->getJson('/api/v1/me/conversations/unread')->assertJsonPath('data.count', 0);

        $this->travel(1)->seconds();
        $this->send($id, 'Yes, still available. Black or gold?', 'device-msg-0002')->assertCreated();
        Sanctum::actingAs($this->buyer);
        $this->getJson('/api/v1/me/conversations/unread')->assertJsonPath('data.count', 1);
        $this->getJson("/api/v1/conversations/{$id}/messages")->assertJsonPath('data.0.body', 'Yes, still available. Black or gold?');
    }

    public function test_contact_details_are_refused_and_unsure_messages_wait_for_a_moderator(): void
    {
        Sanctum::actingAs($this->buyer);
        $id = $this->start()->json('data.id');

        $this->send($id, 'Call me on 0803 123 4567 so we talk')
            ->assertStatus(422)
            ->assertJsonPath('code', 'content_blocked')
            ->assertJsonStructure(['fields' => ['body']]);
        $this->assertSame(0, Message::count());

        $held = $this->send($id, 'Chat me on WhatsApp')
            ->assertCreated()
            ->assertJsonPath('data.status', 'held')
            ->json('data.id');

        Sanctum::actingAs($this->seller);
        $this->getJson('/api/v1/me/conversations')->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/conversations/{$id}/messages")->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/me/conversations/unread')->assertJsonPath('data.count', 0);

        app(ReviewMessage::class)->approve(Message::findOrFail($held), $this->moderator());
        $this->getJson('/api/v1/me/conversations/unread')->assertJsonPath('data.count', 1);
        $this->getJson("/api/v1/conversations/{$id}/messages")->assertJsonPath('data.0.status', 'sent');

        Sanctum::actingAs($this->buyer);
        $refused = $this->send($id, 'Add me on telegram')->json('data.id');
        app(ReviewMessage::class)->reject(Message::findOrFail($refused), $this->moderator(), 'Keep the conversation on WHY ME.');
        $this->getJson("/api/v1/conversations/{$id}/messages")
            ->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.rejection_reason', 'Keep the conversation on WHY ME.');

        Sanctum::actingAs($this->seller);
        $this->getJson("/api/v1/conversations/{$id}/messages")->assertJsonCount(1, 'data');
    }

    public function test_only_the_two_sides_see_a_conversation_and_some_things_cannot_be_messaged(): void
    {
        Sanctum::actingAs($this->buyer);
        $id = $this->start()->json('data.id');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/conversations/{$id}")->assertNotFound();
        $this->getJson("/api/v1/conversations/{$id}/messages")->assertNotFound();
        $this->send($id, 'Hello')->assertNotFound();

        Sanctum::actingAs($this->seller);
        $this->start()->assertStatus(422)->assertJsonPath('code', 'cannot_message_yourself');

        $draft = $this->publishedListing('Draft phone', published: false);
        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/v1/conversations', ['subject_type' => 'listing', 'subject_id' => $draft->id])->assertNotFound();

        Sanctum::actingAs(User::factory()->unverifiedPhone()->create());
        $this->start()->assertForbidden()->assertJsonPath('code', 'phone_unverified');
    }

    public function test_a_moderator_delivers_a_held_message_from_the_queue(): void
    {
        Sanctum::actingAs($this->buyer);
        $id = $this->start()->json('data.id');
        $held = Message::findOrFail($this->send($id, 'Chat me on WhatsApp')->json('data.id'));

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->staff('support'), 'admin')->get('/admin/held-messages')->assertForbidden();

        $this->flushSession();
        $this->actingAs($this->staff('moderator'), 'admin')->get('/admin/held-messages')->assertOk()->assertSee('Chat me on WhatsApp');
        Livewire::test(ManageHeldMessages::class)->callTableAction('deliver', $held);

        $this->assertSame('sent', $held->fresh()->status->value);
        $this->assertDatabaseHas('audit_logs', ['action' => 'message.approved']);
    }

    private function start(): TestResponse
    {
        return $this->postJson('/api/v1/conversations', ['subject_type' => 'listing', 'subject_id' => $this->listing->id]);
    }

    private function send(string $conversation, string $body, ?string $clientId = null): TestResponse
    {
        return $this->postJson("/api/v1/conversations/{$conversation}/messages", array_filter(['body' => $body, 'client_id' => $clientId]));
    }

    private function publishedListing(string $title, bool $published = true): Listing
    {
        $listing = new Listing([
            'seller_id' => $this->seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'phones-'.uniqid(), 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => $title, 'description' => 'Brand new, sealed box.', 'price_kobo' => 14_500_000, 'fulfilment' => ['pickup'],
        ]);
        $listing->status = $published ? 'published' : 'draft';
        $listing->published_at = $published ? now() : null;
        $listing->save();

        return $listing;
    }

    private function moderator(): Admin
    {
        return $this->staff('moderator');
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
