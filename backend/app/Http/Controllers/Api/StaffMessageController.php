<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\StaffMessage;
use App\Models\StaffMessageRecipient;
use App\Models\User;
use App\Support\AttendanceOnlyStaff;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StaffMessageController extends Controller
{
    /** Login staff roles Admin can message (no attendance-only, no admin). */
    private const RECIPIENT_ROLE_SLUGS = [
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

    public function recipientOptions(Request $request): JsonResponse
    {
        if (! $this->isAdmin($request)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $order = array_flip(self::RECIPIENT_ROLE_SLUGS);
        $roles = Role::query()
            ->whereIn('slug', self::RECIPIENT_ROLE_SLUGS)
            ->get(['id', 'name', 'slug'])
            ->sortBy(fn (Role $r) => $order[$r->slug] ?? 999)
            ->values();

        $users = User::query()
            ->with('role:id,name,slug')
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereIn('slug', self::RECIPIENT_ROLE_SLUGS))
            ->orderBy('name')
            ->get(['id', 'name', 'staff_code', 'role_id', 'email']);

        $byRole = [];
        foreach ($roles as $role) {
            $staff = $users
                ->where('role_id', $role->id)
                ->values()
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'staff_code' => $u->staff_code,
                    'email' => $u->email,
                ])
                ->all();

            $byRole[] = [
                'id' => $role->id,
                'slug' => $role->slug,
                'name' => $role->name,
                'staff' => $staff,
            ];
        }

        return response()->json(['data' => $byRole]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        if (! $this->isAdmin($request)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $perPage = min(50, max(10, (int) $request->get('per_page', 20)));
        $paginator = StaffMessage::query()
            ->withCount([
                'recipients',
                'recipients as seen_count' => fn ($q) => $q->whereNotNull('seen_at'),
            ])
            ->with('creator:id,name')
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (StaffMessage $m) => $this->adminListItem($m)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function adminShow(Request $request, StaffMessage $staffMessage): JsonResponse
    {
        if (! $this->isAdmin($request)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $staffMessage->load([
            'creator:id,name',
            'recipients.user:id,name,staff_code,role_id',
            'recipients.user.role:id,name,slug',
        ]);

        return response()->json(['data' => $this->adminDetail($staffMessage)]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->isAdmin($request)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'subject' => ['nullable', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:4000'],
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ]);

        $allowedIds = User::query()
            ->whereIn('id', $data['user_ids'])
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereIn('slug', self::RECIPIENT_ROLE_SLUGS))
            ->pluck('id')
            ->all();

        if (count($allowedIds) === 0) {
            return response()->json(['message' => 'Select at least one staff member.'], 422);
        }

        $message = DB::transaction(function () use ($data, $allowedIds, $request) {
            $message = StaffMessage::query()->create([
                'subject' => trim((string) ($data['subject'] ?? '')) ?: null,
                'body' => trim($data['body']),
                'created_by' => $request->user()->id,
            ]);

            $now = now();
            $rows = collect($allowedIds)->map(fn (int $id) => [
                'staff_message_id' => $message->id,
                'user_id' => $id,
                'seen_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

            StaffMessageRecipient::query()->insert($rows);

            return $message;
        });

        Audit::log(
            'staff_message.send',
            'messages',
            'staff_message',
            $message->id,
            'Sent to '.count($allowedIds).' staff'
        );

        $message->loadCount([
            'recipients',
            'recipients as seen_count' => fn ($q) => $q->whereNotNull('seen_at'),
        ]);
        $message->load('creator:id,name');

        return response()->json([
            'message' => 'Message sent.',
            'data' => $this->adminListItem($message),
        ], 201);
    }

    public function inbox(Request $request): JsonResponse
    {
        $user = $request->user();
        if (AttendanceOnlyStaff::is($user->role?->slug)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $perPage = min(50, max(10, (int) $request->get('per_page', 30)));
        $paginator = StaffMessageRecipient::query()
            ->with(['message.creator:id,name'])
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $unread = StaffMessageRecipient::query()
            ->where('user_id', $user->id)
            ->whereNull('seen_at')
            ->count();

        return response()->json([
            'data' => collect($paginator->items())->map(fn (StaffMessageRecipient $r) => $this->inboxItem($r)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'unread_count' => $unread,
            ],
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $user = $request->user();
        $count = StaffMessageRecipient::query()
            ->where('user_id', $user->id)
            ->whereNull('seen_at')
            ->count();

        return response()->json(['unread_count' => $count]);
    }

    public function showInbox(Request $request, StaffMessage $staffMessage): JsonResponse
    {
        $user = $request->user();
        $recipient = StaffMessageRecipient::query()
            ->where('staff_message_id', $staffMessage->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $recipient) {
            return response()->json(['message' => 'Message not found.'], 404);
        }

        if (! $recipient->seen_at) {
            $recipient->update(['seen_at' => now()]);
        }

        $staffMessage->load('creator:id,name');

        return response()->json([
            'data' => [
                'id' => $staffMessage->id,
                'subject' => $staffMessage->subject ?: 'Message from Admin',
                'body' => $staffMessage->body,
                'sent_at' => $this->fmtDt($staffMessage->created_at),
                'from' => $staffMessage->creator?->name ?: 'Admin',
                'seen_at' => $this->fmtDt($recipient->fresh()->seen_at),
                'is_seen' => true,
            ],
        ]);
    }

    private function isAdmin(Request $request): bool
    {
        return ($request->user()?->role?->slug ?? '') === 'admin';
    }

    private function adminListItem(StaffMessage $m): array
    {
        $total = (int) ($m->recipients_count ?? 0);
        $seen = (int) ($m->seen_count ?? 0);

        return [
            'id' => $m->id,
            'subject' => $m->subject ?: 'Staff message',
            'body_preview' => mb_strimwidth(preg_replace('/\s+/', ' ', $m->body) ?? '', 0, 120, '…'),
            'sent_at' => $this->fmtDt($m->created_at),
            'created_by' => $m->creator?->name ?: 'Admin',
            'recipients_count' => $total,
            'seen_count' => $seen,
            'seen_label' => "{$seen}/{$total} seen",
        ];
    }

    private function adminDetail(StaffMessage $m): array
    {
        $recipients = $m->recipients->map(fn (StaffMessageRecipient $r) => [
            'id' => $r->user_id,
            'name' => $r->user?->name ?: '—',
            'staff_code' => $r->user?->staff_code,
            'role' => $r->user?->role?->name ?: '—',
            'is_seen' => (bool) $r->seen_at,
            'seen_at' => $this->fmtDt($r->seen_at),
        ])->sortBy('name')->values()->all();

        $seen = collect($recipients)->where('is_seen', true)->count();
        $total = count($recipients);

        return [
            'id' => $m->id,
            'subject' => $m->subject ?: 'Staff message',
            'body' => $m->body,
            'sent_at' => $this->fmtDt($m->created_at),
            'created_by' => $m->creator?->name ?: 'Admin',
            'recipients_count' => $total,
            'seen_count' => $seen,
            'seen_label' => "{$seen}/{$total} seen",
            'recipients' => $recipients,
        ];
    }

    private function inboxItem(StaffMessageRecipient $r): array
    {
        $m = $r->message;

        return [
            'id' => $m?->id,
            'subject' => $m?->subject ?: 'Message from Admin',
            'body_preview' => mb_strimwidth(preg_replace('/\s+/', ' ', $m?->body ?? '') ?? '', 0, 100, '…'),
            'sent_at' => $this->fmtDt($m?->created_at),
            'from' => $m?->creator?->name ?: 'Admin',
            'is_seen' => (bool) $r->seen_at,
            'seen_at' => $this->fmtDt($r->seen_at),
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
