<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DirectMessage;
use App\Models\User;
use App\Support\AttendanceOnlyStaff;
use App\Support\Audit;
use App\Support\SecureUpload;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DirectMessageController extends Controller
{
    private const STAFF_SLUGS = [
        'receptionist',
        'gatekeeper',
        'consultant-psychiatrist',
        'medical-officer',
        'nurse',
        'finance',
        'dispenser',
        'inventory-manager',
        'cook',
        'clinical-psychologist',
        'maulana',
    ];

    public function contacts(Request $request): JsonResponse
    {
        $me = $request->user();
        if (! $this->canUseMessages($me)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $isAdmin = $this->isAdmin($me);
        $contacts = $isAdmin
            ? $this->staffUsers()
            : $this->adminUsers();

        $peerIds = $contacts->pluck('id')->map(fn ($id) => (int) $id)->all();
        $meId = (int) $me->id;

        $unreadByPeer = collect();
        $mySentByPeer = collect();
        $lastByPeer = [];

        if ($peerIds !== []) {
            $unreadByPeer = DirectMessage::query()
                ->selectRaw('sender_id, COUNT(*) as c')
                ->where('recipient_id', $meId)
                ->whereIn('sender_id', $peerIds)
                ->whereNull('seen_at')
                ->groupBy('sender_id')
                ->pluck('c', 'sender_id');

            $mySentByPeer = DirectMessage::query()
                ->selectRaw('recipient_id, COUNT(*) as c')
                ->where('sender_id', $meId)
                ->whereIn('recipient_id', $peerIds)
                ->groupBy('recipient_id')
                ->pluck('c', 'recipient_id');

            // One pass for latest message per peer (MAX(id) = latest for auto-increment ids)
            $latestRows = DB::table('direct_messages')
                ->selectRaw("CASE WHEN sender_id = {$meId} THEN recipient_id ELSE sender_id END as peer_id, MAX(id) as max_id")
                ->where(function ($q) use ($meId, $peerIds) {
                    $q->where(function ($qq) use ($meId, $peerIds) {
                        $qq->where('sender_id', $meId)->whereIn('recipient_id', $peerIds);
                    })->orWhere(function ($qq) use ($meId, $peerIds) {
                        $qq->where('recipient_id', $meId)->whereIn('sender_id', $peerIds);
                    });
                })
                ->groupBy(DB::raw("CASE WHEN sender_id = {$meId} THEN recipient_id ELSE sender_id END"))
                ->get();

            $latestMessages = DirectMessage::query()
                ->whereIn('id', $latestRows->pluck('max_id')->all())
                ->get()
                ->keyBy('id');

            foreach ($latestRows as $row) {
                $msg = $latestMessages->get($row->max_id);
                if ($msg) {
                    $lastByPeer[(int) $row->peer_id] = $msg;
                }
            }
        }

        $data = $contacts->map(function (User $peer) use ($meId, $unreadByPeer, $mySentByPeer, $lastByPeer) {
            $peerId = (int) $peer->id;
            /** @var DirectMessage|null $last */
            $last = $lastByPeer[$peerId] ?? null;

            return [
                'id' => $peer->id,
                'name' => $peer->name,
                'staff_code' => $peer->staff_code,
                'role' => $peer->role?->name,
                'role_slug' => $peer->role?->slug,
                'photo_url' => SecureUpload::url($peer->photo_path),
                'unread_count' => (int) ($unreadByPeer->get($peerId) ?? $unreadByPeer->get((string) $peerId) ?? 0),
                'my_sent_count' => (int) ($mySentByPeer->get($peerId) ?? $mySentByPeer->get((string) $peerId) ?? 0),
                'limit' => DirectMessage::PER_SIDE_LIMIT,
                'last_at' => $last?->created_at?->toIso8601String(),
                'last_message' => $last ? [
                    'body' => mb_strimwidth(preg_replace('/\s+/', ' ', $last->body) ?? '', 0, 80, '…'),
                    'sent_at' => $this->fmtDt($last->created_at),
                    'is_mine' => (int) $last->sender_id === $meId,
                ] : null,
            ];
        })
            ->sortByDesc(fn ($row) => $row['last_at'] ?: '')
            ->values();

        return response()->json(['data' => $data]);
    }

    /**
     * Lightweight inbox for the SMS icon dropdown — only peers with message history.
     * Avoids loading the full staff contact list.
     */
    public function inbox(Request $request): JsonResponse
    {
        $me = $request->user();
        if (! $this->canUseMessages($me)) {
            return response()->json(['data' => [], 'unread_count' => 0]);
        }

        $meId = (int) $me->id;

        $unreadTotal = (int) DirectMessage::query()
            ->where('recipient_id', $meId)
            ->whereNull('seen_at')
            ->count();

        $latestRows = DB::table('direct_messages')
            ->selectRaw("CASE WHEN sender_id = {$meId} THEN recipient_id ELSE sender_id END as peer_id, MAX(id) as max_id")
            ->where(function ($q) use ($meId) {
                $q->where('sender_id', $meId)->orWhere('recipient_id', $meId);
            })
            ->groupBy(DB::raw("CASE WHEN sender_id = {$meId} THEN recipient_id ELSE sender_id END"))
            ->get();

        if ($latestRows->isEmpty()) {
            return response()->json(['data' => [], 'unread_count' => $unreadTotal]);
        }

        $peerIds = $latestRows->pluck('peer_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $maxIds = $latestRows->pluck('max_id')->all();

        $latestMessages = DirectMessage::query()
            ->whereIn('id', $maxIds)
            ->get()
            ->keyBy('id');

        $unreadByPeer = DirectMessage::query()
            ->selectRaw('sender_id, COUNT(*) as c')
            ->where('recipient_id', $meId)
            ->whereIn('sender_id', $peerIds)
            ->whereNull('seen_at')
            ->groupBy('sender_id')
            ->pluck('c', 'sender_id');

        $peers = User::query()
            ->with('role:id,name,slug')
            ->whereIn('id', $peerIds)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $data = $latestRows
            ->map(function ($row) use ($meId, $latestMessages, $unreadByPeer, $peers) {
                $peerId = (int) $row->peer_id;
                $peer = $peers->get($peerId);
                if (! $peer) {
                    return null;
                }
                /** @var DirectMessage|null $last */
                $last = $latestMessages->get($row->max_id);
                if (! $last) {
                    return null;
                }

                return [
                    'id' => $peer->id,
                    'name' => $peer->name,
                    'staff_code' => $peer->staff_code,
                    'role' => $peer->role?->name,
                    'role_slug' => $peer->role?->slug,
                    'photo_url' => SecureUpload::url($peer->photo_path),
                    'unread_count' => (int) ($unreadByPeer->get($peerId) ?? $unreadByPeer->get((string) $peerId) ?? 0),
                    'last_at' => $last->created_at?->toIso8601String(),
                    'last_message' => [
                        'body' => mb_strimwidth(preg_replace('/\s+/', ' ', $last->body) ?? '', 0, 80, '…'),
                        'sent_at' => $this->fmtDt($last->created_at),
                        'is_mine' => (int) $last->sender_id === $meId,
                    ],
                ];
            })
            ->filter()
            ->sortByDesc(fn ($row) => $row['last_at'] ?: '')
            ->values()
            ->take(40)
            ->values();

        return response()->json([
            'data' => $data,
            'unread_count' => $unreadTotal,
        ]);
    }

    public function thread(Request $request, User $user): JsonResponse
    {
        $me = $request->user();
        $user->loadMissing('role:id,name,slug');
        if (! $this->canChatWith($me, $user)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        DirectMessage::query()
            ->where('sender_id', $user->id)
            ->where('recipient_id', $me->id)
            ->whereNull('seen_at')
            ->update(['seen_at' => now()]);

        $messages = DirectMessage::query()
            ->where(function ($q) use ($me, $user) {
                $q->where(fn ($qq) => $qq->where('sender_id', $me->id)->where('recipient_id', $user->id))
                    ->orWhere(fn ($qq) => $qq->where('sender_id', $user->id)->where('recipient_id', $me->id));
            })
            ->orderBy('created_at')
            ->get();

        $mySent = $messages->where('sender_id', $me->id)->count();

        return response()->json([
            'data' => [
                'peer' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'staff_code' => $user->staff_code,
                    'role' => $user->role?->name,
                    'photo_url' => SecureUpload::url($user->photo_path),
                ],
                'my_sent_count' => $mySent,
                'limit' => DirectMessage::PER_SIDE_LIMIT,
                'messages' => $messages->map(fn (DirectMessage $m) => $this->messagePayload($m, $me->id))->all(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $me = $request->user();
        if (! $this->canUseMessages($me)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
            'recipient_ids' => ['required', 'array', 'min:1'],
            'recipient_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ]);

        $body = trim($data['body']);
        $recipients = User::query()
            ->with('role:id,slug,name')
            ->whereIn('id', $data['recipient_ids'])
            ->where('is_active', true)
            ->get();

        $allowed = $recipients->filter(fn (User $u) => $this->canChatWith($me, $u))->values();
        if ($allowed->isEmpty()) {
            return response()->json(['message' => 'Select at least one valid staff member.'], 422);
        }

        $blocked = [];
        foreach ($allowed as $peer) {
            if ($this->sentCount($me->id, $peer->id) >= DirectMessage::PER_SIDE_LIMIT) {
                $blocked[] = [
                    'id' => $peer->id,
                    'name' => $peer->name,
                    'my_sent_count' => DirectMessage::PER_SIDE_LIMIT,
                    'limit' => DirectMessage::PER_SIDE_LIMIT,
                ];
            }
        }

        if ($blocked !== []) {
            return response()->json([
                'message' => 'Message limit reached. Delete previous messages in this chat to send more.',
                'code' => 'LIMIT_REACHED',
                'data' => ['blocked' => $blocked],
            ], 422);
        }

        $created = DB::transaction(function () use ($allowed, $me, $body) {
            $rows = [];
            foreach ($allowed as $peer) {
                $rows[] = DirectMessage::query()->create([
                    'sender_id' => $me->id,
                    'recipient_id' => $peer->id,
                    'body' => $body,
                    'seen_at' => null,
                ]);
            }

            return $rows;
        });

        Audit::log(
            'direct_message.send',
            'messages',
            'direct_message',
            $created[0]->id ?? null,
            'Sent to '.count($created).' recipient(s)'
        );

        return response()->json([
            'message' => 'Message sent.',
            'data' => [
                'sent_count' => count($created),
                'messages' => collect($created)->map(fn (DirectMessage $m) => $this->messagePayload($m, $me->id))->all(),
            ],
        ], 201);
    }

    public function destroy(Request $request, DirectMessage $directMessage): JsonResponse
    {
        $me = $request->user();
        if ((int) $directMessage->sender_id !== (int) $me->id) {
            return response()->json(['message' => 'You can only delete your own messages.'], 403);
        }

        $peerId = (int) $directMessage->recipient_id;
        $directMessage->delete();

        return response()->json([
            'message' => 'Message deleted.',
            'data' => [
                'peer_id' => $peerId,
                'my_sent_count' => $this->sentCount($me->id, $peerId),
                'limit' => DirectMessage::PER_SIDE_LIMIT,
            ],
        ]);
    }

    public function destroyMineForPeer(Request $request, User $user): JsonResponse
    {
        $me = $request->user();
        if (! $this->canChatWith($me, $user)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $deleted = DirectMessage::query()
            ->where('sender_id', $me->id)
            ->where('recipient_id', $user->id)
            ->delete();

        Audit::log(
            'direct_message.delete_all_mine',
            'messages',
            'user',
            $user->id,
            'Deleted '.$deleted.' own message(s) in chat'
        );

        return response()->json([
            'message' => 'All your messages in this chat were deleted.',
            'data' => [
                'peer_id' => $user->id,
                'deleted' => $deleted,
                'my_sent_count' => 0,
                'limit' => DirectMessage::PER_SIDE_LIMIT,
            ],
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $me = $request->user();
        if (! $this->canUseMessages($me)) {
            return response()->json(['unread_count' => 0]);
        }

        $count = DirectMessage::query()
            ->where('recipient_id', $me->id)
            ->whereNull('seen_at')
            ->count();

        return response()->json(['unread_count' => $count]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $me = $request->user();
        if (! $this->canUseMessages($me)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $updated = DirectMessage::query()
            ->where('recipient_id', $me->id)
            ->whereNull('seen_at')
            ->update(['seen_at' => now()]);

        return response()->json([
            'message' => 'All messages marked as seen.',
            'updated' => $updated,
            'unread_count' => 0,
        ]);
    }

    public function myMessagesForPeer(Request $request, User $user): JsonResponse
    {
        $me = $request->user();
        if (! $this->canChatWith($me, $user)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $rows = DirectMessage::query()
            ->where('sender_id', $me->id)
            ->where('recipient_id', $user->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'data' => [
                'peer' => ['id' => $user->id, 'name' => $user->name],
                'my_sent_count' => $rows->count(),
                'limit' => DirectMessage::PER_SIDE_LIMIT,
                'messages' => $rows->map(fn (DirectMessage $m) => $this->messagePayload($m, $me->id))->all(),
            ],
        ]);
    }

    private function sentCount(int $meId, int $peerId): int
    {
        return DirectMessage::query()
            ->where('sender_id', $meId)
            ->where('recipient_id', $peerId)
            ->count();
    }

    private function staffUsers()
    {
        return User::query()
            ->with('role:id,name,slug')
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereIn('slug', self::STAFF_SLUGS))
            ->orderBy('name')
            ->get();
    }

    private function adminUsers()
    {
        return User::query()
            ->with('role:id,name,slug')
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->where('slug', 'admin'))
            ->orderBy('name')
            ->get();
    }

    private function canUseMessages(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        $slug = $user->role?->slug;
        if (AttendanceOnlyStaff::is($slug)) {
            return false;
        }

        return $slug === 'admin' || in_array($slug, self::STAFF_SLUGS, true);
    }

    private function isAdmin(?User $user): bool
    {
        return ($user?->role?->slug ?? '') === 'admin';
    }

    private function canChatWith(User $me, User $peer): bool
    {
        if (! $me->is_active || ! $peer->is_active) {
            return false;
        }
        if ((int) $me->id === (int) $peer->id) {
            return false;
        }
        if (! $this->canUseMessages($me) || ! $this->canUseMessages($peer)) {
            return false;
        }

        $meAdmin = $this->isAdmin($me);
        $peerAdmin = $this->isAdmin($peer);

        // Admin ↔ staff only (not staff↔staff, not admin↔admin)
        return ($meAdmin && ! $peerAdmin) || (! $meAdmin && $peerAdmin);
    }

    private function messagePayload(DirectMessage $m, int $meId): array
    {
        return [
            'id' => $m->id,
            'body' => $m->body,
            'sender_id' => $m->sender_id,
            'recipient_id' => $m->recipient_id,
            'is_mine' => (int) $m->sender_id === (int) $meId,
            'seen_at' => $this->fmtDt($m->seen_at),
            'is_seen' => (bool) $m->seen_at,
            'sent_at' => $this->fmtDt($m->created_at),
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }

    private function fmtDt(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }
        try {
            return Carbon::parse($value)->timezone(config('app.timezone'))->format('j M Y, g:i a');
        } catch (\Throwable) {
            return (string) $value;
        }
    }
}
