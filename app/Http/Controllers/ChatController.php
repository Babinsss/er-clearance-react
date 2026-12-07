<?php

namespace App\Http\Controllers;

use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        $unreadBySender = ChatMessage::query()
            ->where('recipient_id', $currentUser->id)
            ->whereNull('read_at')
            ->selectRaw('sender_id, COUNT(*) as unread_count')
            ->groupBy('sender_id')
            ->pluck('unread_count', 'sender_id');

        $sentMaxIds = ChatMessage::query()
            ->where('sender_id', $currentUser->id)
            ->selectRaw('recipient_id as peer_id, MAX(id) as max_id')
            ->groupBy('recipient_id')
            ->pluck('max_id', 'peer_id');

        $receivedMaxIds = ChatMessage::query()
            ->where('recipient_id', $currentUser->id)
            ->selectRaw('sender_id as peer_id, MAX(id) as max_id')
            ->groupBy('sender_id')
            ->pluck('max_id', 'peer_id');

        $latestIds = $sentMaxIds->toArray();
        foreach ($receivedMaxIds as $peerId => $maxId) {
            if (!isset($latestIds[$peerId]) || $maxId > $latestIds[$peerId]) {
                $latestIds[$peerId] = $maxId;
            }
        }

        $latestMessagesByPeer = empty($latestIds)
            ? collect()
            : ChatMessage::query()
                ->whereIn('id', array_values($latestIds))
                ->get()
                ->keyBy(fn (ChatMessage $message) => $message->sender_id === $currentUser->id ? $message->recipient_id : $message->sender_id);

        $otherUsers = User::query()
            ->where('id', '!=', $currentUser->id)
            ->orderBy('department')
            ->orderBy('name')
            ->get(['id', 'name', 'department', 'is_online', 'last_seen_at']);

        $onlineUsers = [];
        $recentOfflineContacts = [];

        foreach ($otherUsers as $peer) {
            $isOnline = $peer->isCurrentlyOnline();
            $unreadCount = (int) ($unreadBySender->get($peer->id) ?? 0);
            /** @var ChatMessage|null $latestMessage */
            $latestMessage = $latestMessagesByPeer->get($peer->id);

            if (!$isOnline && $unreadCount === 0 && !$latestMessage) {
                continue;
            }

            $entry = [
                'id' => $peer->id,
                'name' => $peer->name,
                'department' => $peer->department,
                'is_online' => $isOnline,
                'last_seen_human' => $peer->last_seen_at ? $peer->last_seen_at->diffForHumans() : 'Never logged in',
                'unread_count' => $unreadCount,
                'last_message' => $latestMessage ? mb_strimwidth($latestMessage->body, 0, 80, '...') : null,
                'last_message_is_mine' => $latestMessage ? $latestMessage->sender_id === $currentUser->id : false,
                'last_message_at' => $latestMessage?->created_at?->toIso8601String(),
                'last_message_time' => $latestMessage?->created_at?->format('h:i A'),
            ];

            if ($isOnline) {
                $onlineUsers[] = $entry;
            } else {
                $recentOfflineContacts[] = $entry;
            }
        }

        $sortContacts = static function (array $a, array $b): int {
            if ($a['unread_count'] !== $b['unread_count']) {
                return $b['unread_count'] <=> $a['unread_count'];
            }
            if ($a['last_message_at'] !== $b['last_message_at']) {
                return strcmp((string) $b['last_message_at'], (string) $a['last_message_at']);
            }
            return strcmp($a['name'], $b['name']);
        };

        usort($onlineUsers, $sortContacts);
        usort($recentOfflineContacts, $sortContacts);

        return response()->json([
            'online_users' => $onlineUsers,
            'recent_offline_contacts' => $recentOfflineContacts,
            'total_unread' => (int) $unreadBySender->sum(),
        ]);
    }

    public function messages(Request $request, User $user): JsonResponse
    {
        $currentUser = $request->user();

        if ($user->id === $currentUser->id) {
            return response()->json([
                'message' => 'You cannot open a chat with yourself.',
            ], 422);
        }

        if ($request->boolean('mark_read', true)) {
            ChatMessage::query()
                ->where('sender_id', $user->id)
                ->where('recipient_id', $currentUser->id)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);
        }

        $messages = ChatMessage::query()
            ->where(function ($outer) use ($currentUser, $user) {
                $outer->where(function ($query) use ($currentUser, $user) {
                    $query->where('sender_id', $currentUser->id)
                        ->where('recipient_id', $user->id);
                })->orWhere(function ($query) use ($currentUser, $user) {
                    $query->where('sender_id', $user->id)
                        ->where('recipient_id', $currentUser->id);
                });
            })
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (ChatMessage $message) => $this->serializeMessage($message));

        return response()->json([
            'peer' => [
                'id' => $user->id,
                'name' => $user->name,
                'department' => $user->department,
                'is_online' => $user->isCurrentlyOnline(),
                'last_seen_human' => $user->last_seen_at ? $user->last_seen_at->diffForHumans() : 'Never logged in',
            ],
            'messages' => $messages,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        $validated = $request->validate([
            'recipient_id' => ['required', 'integer', 'exists:users,id'],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        if ((int) $validated['recipient_id'] === $currentUser->id) {
            return response()->json([
                'message' => 'You cannot send a message to yourself.',
            ], 422);
        }

        $body = trim($validated['body']);
        if ($body === '') {
            return response()->json([
                'message' => 'Message cannot be empty.',
            ], 422);
        }

        $message = ChatMessage::create([
            'sender_id' => $currentUser->id,
            'recipient_id' => (int) $validated['recipient_id'],
            'body' => $body,
        ]);

        return response()->json([
            'message' => $this->serializeMessage($message),
        ], 201);
    }

    public function markRead(Request $request, User $user): JsonResponse
    {
        $updated = ChatMessage::query()
            ->where('sender_id', $user->id)
            ->where('recipient_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'updated' => $updated,
        ]);
    }

    private function serializeMessage(ChatMessage $message): array
    {
        return [
            'id' => $message->id,
            'sender_id' => $message->sender_id,
            'recipient_id' => $message->recipient_id,
            'body' => $message->body,
            'read_at' => $message->read_at?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
            'time_label' => $message->created_at?->format('h:i A'),
            'date_label' => $message->created_at?->format('M d'),
        ];
    }
}
