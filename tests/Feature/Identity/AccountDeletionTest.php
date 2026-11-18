<?php

namespace Tests\Feature\Identity;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\SavedListing;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Location;
use Database\Seeders\DraftTermsSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Deleting an account (ACC05, NFR05, AT58) and changing the password (ACC03).
 */
class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $buyer;

    private Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LanguageSeeder::class, TaxonomySeeder::class, DraftTermsSeeder::class]);
        Event::fake([OrderUpdated::class]);

        $this->seller = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Okafor', 'email' => 'ada@example.test']);
        $this->buyer = User::factory()->create(['first_name' => 'Bisi', 'last_name' => 'Bello']);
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

    public function test_an_open_paid_order_blocks_deletion_on_both_sides_and_nothing_changes(): void
    {
        $this->order(['fulfilment_state' => 'paid', 'funds_state' => 'held']);

        foreach ([$this->seller, $this->buyer] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/me/deletion')->assertOk()
                ->assertJsonPath('data.can_delete', false)
                ->assertJsonPath('data.blockers.orders_open', 1);
            $this->postJson('/api/v1/me/deletion', ['password' => 'password'])
                ->assertStatus(409)
                ->assertJsonPath('code', 'account_deletion_blocked');
        }

        $this->assertNotNull(User::find($this->seller->id));
        $this->assertSame('published', $this->listing->fresh()->status->value);
    }

    public function test_money_still_waiting_for_release_blocks_deletion_even_when_the_order_is_completed(): void
    {
        $this->order(['fulfilment_state' => 'completed', 'funds_state' => 'release_eligible']);
        Sanctum::actingAs($this->seller);

        $this->getJson('/api/v1/me/deletion')->assertJsonPath('data.blockers.orders_open', 1);
    }

    public function test_the_wrong_password_is_refused(): void
    {
        Sanctum::actingAs($this->seller);

        $this->postJson('/api/v1/me/deletion', ['password' => 'not-it'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'password_incorrect');
        $this->assertNotNull(User::find($this->seller->id));
    }

    public function test_deleting_removes_personal_data_keeps_finished_orders_and_lets_the_phone_sign_up_again(): void
    {
        $finished = $this->order(['fulfilment_state' => 'completed', 'funds_state' => 'released', 'delivery_details' => 'Opposite the market, blue gate']);
        $unpaid = $this->order(['fulfilment_state' => 'awaiting_payment', 'funds_state' => 'awaiting_collection', 'paid_at' => null]);
        SavedListing::create(['user_id' => $this->seller->id, 'listing_id' => $this->listing->id]);
        $chat = Conversation::create(['subject_type' => 'listing', 'subject_id' => $this->listing->id, 'buyer_id' => $this->buyer->id, 'seller_id' => $this->seller->id]);
        $this->seller->createToken('device:other');
        $phone = $this->seller->phone;

        Sanctum::actingAs($this->seller);
        $this->getJson('/api/v1/me/deletion')->assertJsonPath('data.can_delete', true);
        $this->postJson('/api/v1/me/deletion', ['password' => 'password'])->assertNoContent();

        $gone = User::withTrashed()->findOrFail($this->seller->id);
        $this->assertTrue($gone->trashed());
        $this->assertSame(['Deleted', 'Account', null], [$gone->first_name, $gone->last_name, $gone->email]);
        $this->assertNotSame($phone, $gone->phone);
        $this->assertFalse(Hash::check('password', $gone->password));
        $this->assertSame(0, $gone->tokens()->count());

        // The marketplace no longer shows them; chats are closed; saved items are gone.
        $this->assertSame('removed', Listing::withTrashed()->findOrFail($this->listing->id)->status->value);
        $this->assertNotNull($chat->fresh()->closed_at);
        $this->assertSame(0, SavedListing::where('user_id', $this->seller->id)->count());

        // Orders stay as the record; the unpaid one is cancelled; the buyer's directions are kept
        // because the buyer did not delete their account.
        $this->assertSame('completed', $finished->fresh()->fulfilment_state->value);
        $this->assertSame('Opposite the market, blue gate', $finished->fresh()->delivery_details);
        $this->assertSame('cancelled', $unpaid->fresh()->fulfilment_state->value);

        $this->assertDatabaseHas('audit_logs', ['action' => 'user.deleted', 'subject_id' => $this->seller->id]);

        // The same phone number can make a new account.
        $this->assertFalse(User::where('phone', $phone)->exists());
    }

    public function test_a_buyer_who_deletes_loses_their_delivery_directions_on_past_orders(): void
    {
        $order = $this->order(['fulfilment_state' => 'completed', 'funds_state' => 'released', 'delivery_details' => 'Opposite the market, blue gate']);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/v1/me/deletion', ['password' => 'password'])->assertNoContent();

        $this->assertNull($order->fresh()->delivery_details);
        $this->assertSame('completed', $order->fresh()->fulfilment_state->value);
    }

    public function test_changing_the_password_needs_the_current_one_and_signs_out_other_sessions(): void
    {
        $this->seller->createToken('device:phone');
        $this->seller->createToken('device:laptop');
        $current = $this->seller->createToken('device:this');

        $this->withToken($current->plainTextToken)
            ->postJson('/api/v1/me/password', ['current_password' => 'wrong', 'password' => 'new-password-1'])
            ->assertStatus(422)->assertJsonPath('code', 'password_incorrect');
        $this->withToken($current->plainTextToken)
            ->postJson('/api/v1/me/password', ['current_password' => 'password', 'password' => 'password'])
            ->assertStatus(422)->assertJsonPath('code', 'password_unchanged');

        $this->withToken($current->plainTextToken)
            ->postJson('/api/v1/me/password', ['current_password' => 'password', 'password' => 'new-password-1'])
            ->assertNoContent();

        $this->assertTrue(Hash::check('new-password-1', $this->seller->fresh()->password));
        $this->assertSame([$current->accessToken->id], $this->seller->tokens()->pluck('id')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.password_changed', 'subject_id' => $this->seller->id]);
    }

    public function test_the_privacy_policy_is_public(): void
    {
        TermsVersion::create(['type' => 'privacy', 'version' => '1.0', 'locale' => 'en', 'title' => 'WHY ME Privacy Policy', 'body' => str_repeat('Text. ', 50), 'published_at' => now()]);

        $this->getJson('/api/v1/terms/privacy')->assertOk()->assertJsonPath('data.title', 'WHY ME Privacy Policy');
    }

    /** @param array<string, mixed> $overrides */
    private function order(array $overrides): Order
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
            'paid_at' => now(),
        ])->save();

        return $order;
    }
}
