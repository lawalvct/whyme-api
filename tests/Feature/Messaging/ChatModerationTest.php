<?php

namespace Tests\Feature\Messaging;

use App\Filament\Resources\Conversations\ConversationResource;
use App\Filament\Resources\Conversations\Pages\ListConversations;
use App\Filament\Resources\Conversations\Pages\ViewConversation;
use App\Filament\Resources\Conversations\RelationManagers\MessagesRelationManager;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Events\ConversationUpdated;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\StaffRolesSeeder;
use Database\Seeders\TaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class ChatModerationTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private Conversation $conversation;

    private Message $message;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, StaffRolesSeeder::class]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $seller = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Okafor']);
        $this->buyer = User::factory()->create(['first_name' => 'Bisi', 'last_name' => 'Bello']);
        $listing = new Listing([
            'seller_id' => $seller->id, 'kind' => 'product',
            'category_id' => Category::create(['type' => 'product', 'slug' => 'phones', 'name' => ['en' => 'Phones']])->id,
            'location_id' => Location::where('slug', 'warri-south')->firstOrFail()->id,
            'title' => 'Tecno Spark 20', 'description' => 'Brand new, sealed box.', 'price_kobo' => 14_500_000, 'fulfilment' => ['pickup'],
        ]);
        $listing->status = 'published';
        $listing->published_at = now();
        $listing->save();

        Sanctum::actingAs($this->buyer);
        $id = $this->postJson('/api/v1/conversations', ['subject_type' => 'listing', 'subject_id' => $listing->id])->json('data.id');
        $this->conversation = Conversation::findOrFail($id);
        $this->message = Message::findOrFail(
            $this->postJson("/api/v1/conversations/{$id}/messages", ['body' => 'Is it still available?'])->json('data.id'),
        );
    }

    public function test_only_staff_with_chat_access_see_chats_and_reading_one_needs_a_reason(): void
    {
        $this->actingAs($this->staff('moderator'), 'admin')->get('/admin/conversations')->assertForbidden();

        $this->flushSession();
        $owner = $this->staff('super-admin');
        $this->actingAs($owner, 'admin')->get('/admin/conversations')->assertOk()->assertSee('Tecno Spark 20');

        // Opening the address directly, without a reason, goes back to the list.
        $this->get(ConversationResource::getUrl('view', ['record' => $this->conversation]))
            ->assertRedirect(ConversationResource::getUrl('index'));

        Livewire::test(ListConversations::class)
            ->callTableAction('open', $this->conversation, data: ['reason' => 'Buyer reported the seller asking for payment outside'])
            ->assertRedirect(ConversationResource::getUrl('view', ['record' => $this->conversation]));

        $this->assertTrue(AuditLog::where('action', 'conversation.accessed')->where('actor_id', $owner->getKey())->exists());
        $this->get(ConversationResource::getUrl('view', ['record' => $this->conversation]))->assertOk();
    }

    public function test_a_removed_message_shows_as_removed_to_both_sides(): void
    {
        Event::fake([ConversationUpdated::class]);
        $this->actingAs($this->staff('super-admin'), 'admin');

        Livewire::test(MessagesRelationManager::class, ['ownerRecord' => $this->conversation, 'pageClass' => ViewConversation::class])
            ->callTableAction('remove', $this->message, data: ['reason' => 'Test removal by staff']);

        $this->assertSame('removed', $this->message->fresh()->status->value);
        $this->assertTrue(AuditLog::where('action', 'message.removed')->exists());
        Event::assertDispatched(ConversationUpdated::class);

        foreach ([$this->buyer, $this->conversation->seller] as $user) {
            Sanctum::actingAs($user);
            $this->getJson("/api/v1/conversations/{$this->conversation->id}/messages")
                ->assertJsonPath('data.0.status', 'removed')
                ->assertJsonPath('data.0.body', null);
            $this->getJson("/api/v1/conversations/{$this->conversation->id}")->assertJsonPath('data.last_message.body', null);
        }
    }

    public function test_a_closed_chat_can_be_read_but_not_written_to_until_reopened(): void
    {
        $this->actingAs($this->staff('super-admin'), 'admin');
        $this->session([ViewConversation::accessKey($this->conversation) => 'Dispute review']);

        Livewire::test(ViewConversation::class, ['record' => $this->conversation->getKey()])
            ->callAction('close', data: ['reason' => 'Closed while WHY ME reviews a report.']);

        Sanctum::actingAs($this->buyer);
        $this->getJson("/api/v1/conversations/{$this->conversation->id}")
            ->assertJsonPath('data.closed', true)
            ->assertJsonPath('data.closed_reason', 'Closed while WHY ME reviews a report.');
        $this->postJson("/api/v1/conversations/{$this->conversation->id}/messages", ['body' => 'Hello?'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'conversation_closed');
        $this->getJson("/api/v1/conversations/{$this->conversation->id}/messages")->assertJsonCount(1, 'data');

        $this->session([ViewConversation::accessKey($this->conversation) => 'Dispute review']);
        Livewire::test(ViewConversation::class, ['record' => $this->conversation->getKey()])->callAction('reopen');

        $this->postJson("/api/v1/conversations/{$this->conversation->id}/messages", ['body' => 'Hello again'])->assertCreated();
        $this->assertTrue(AuditLog::where('action', 'conversation.closed')->exists());
        $this->assertTrue(AuditLog::where('action', 'conversation.reopened')->exists());
    }

    private function staff(string $role): Admin
    {
        $admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $admin->assignRole($role);

        return $admin;
    }
}
