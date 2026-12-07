<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_access_staff_chat_endpoints(): void
    {
        $user = User::factory()->create();

        $this->getJson(route('chat.summary'))->assertUnauthorized();
        $this->getJson(route('chat.messages', $user))->assertUnauthorized();
        $this->postJson(route('chat.messages.store'), [
            'recipient_id' => $user->id,
            'body' => 'Hello',
        ])->assertUnauthorized();
    }

    public function test_summary_lists_online_users_and_unread_counts(): void
    {
        $me = User::factory()->create([
            'department' => 'Ward 1',
            'is_online' => true,
            'last_seen_at' => now(),
        ]);

        $onlinePeer = User::factory()->create([
            'name' => 'Online Nurse',
            'department' => 'Ward 2',
            'is_online' => true,
            'last_seen_at' => now()->subMinute(),
        ]);

        $stalePeer = User::factory()->create([
            'name' => 'Stale User',
            'department' => 'Billing',
            'is_online' => true,
            'last_seen_at' => now()->subMinutes(10),
        ]);

        $offlineWithMessage = User::factory()->create([
            'name' => 'Offline Cashier',
            'department' => 'Cashier',
            'is_online' => false,
            'last_seen_at' => now()->subHours(2),
        ]);

        ChatMessage::create([
            'sender_id' => $onlinePeer->id,
            'recipient_id' => $me->id,
            'body' => 'Patient cleared in Ward 2',
        ]);

        ChatMessage::create([
            'sender_id' => $offlineWithMessage->id,
            'recipient_id' => $me->id,
            'body' => 'Left a note before logging out',
        ]);

        // Unrelated message between two other users must not leak into summary
        ChatMessage::create([
            'sender_id' => $stalePeer->id,
            'recipient_id' => $onlinePeer->id,
            'body' => 'Private note',
        ]);

        $response = $this->actingAs($me)->getJson(route('chat.summary'));

        $response->assertOk()
            ->assertJsonPath('total_unread', 2);

        $onlineIds = collect($response->json('online_users'))->pluck('id')->all();
        $offlineIds = collect($response->json('recent_offline_contacts'))->pluck('id')->all();

        $this->assertSame([$onlinePeer->id], $onlineIds);
        $this->assertSame([$offlineWithMessage->id], $offlineIds);
        $this->assertNotContains($me->id, $onlineIds);
        $this->assertNotContains($stalePeer->id, $onlineIds);
        $this->assertNotContains($stalePeer->id, $offlineIds);
    }

    public function test_users_can_send_and_read_direct_messages(): void
    {
        $sender = User::factory()->create([
            'department' => 'Ward 1',
            'is_online' => true,
            'last_seen_at' => now(),
        ]);

        $recipient = User::factory()->create([
            'department' => 'Pharmacy',
            'is_online' => true,
            'last_seen_at' => now(),
        ]);

        $other = User::factory()->create([
            'department' => 'Billing',
            'is_online' => true,
            'last_seen_at' => now(),
        ]);

        $sendResponse = $this->actingAs($sender)->postJson(route('chat.messages.store'), [
            'recipient_id' => $recipient->id,
            'body' => '  Please check room 204 meds.  ',
        ]);

        $sendResponse->assertCreated()
            ->assertJsonPath('message.body', 'Please check room 204 meds.')
            ->assertJsonPath('message.sender_id', $sender->id)
            ->assertJsonPath('message.recipient_id', $recipient->id);

        // Message between sender and other user must not appear in sender<->recipient thread
        ChatMessage::create([
            'sender_id' => $sender->id,
            'recipient_id' => $other->id,
            'body' => 'Different thread',
        ]);

        // Polling with mark_read=0 keeps message unread
        $this->actingAs($recipient)
            ->getJson(route('chat.messages', ['user' => $sender->id, 'mark_read' => 0]))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.read_at', null);

        // Opening thread marks incoming message read
        $readResponse = $this->actingAs($recipient)
            ->getJson(route('chat.messages', $sender));

        $readResponse->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.body', 'Please check room 204 meds.');

        $this->assertDatabaseMissing('chat_messages', [
            'sender_id' => $sender->id,
            'recipient_id' => $recipient->id,
            'read_at' => null,
        ]);
    }

    public function test_cannot_send_blank_message_or_message_self(): void
    {
        $user = User::factory()->create();
        $peer = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('chat.messages.store'), [
                'recipient_id' => $user->id,
                'body' => 'Hello self',
            ])
            ->assertStatus(422);

        $this->actingAs($user)
            ->postJson(route('chat.messages.store'), [
                'recipient_id' => $peer->id,
                'body' => '   ',
            ])
            ->assertStatus(422);
    }
}
