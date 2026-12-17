<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OwnerDraw;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OwnerDrawController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 20), 1), 50);

        $query = OwnerDraw::query()
            ->with('creator:id,name,staff_code')
            ->latest('draw_date')
            ->latest('id');

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        } else {
            $query->where('status', 'posted');
        }

        $date = trim((string) $request->get('date', ''));
        $year = $request->integer('year') ?: null;
        $month = $request->integer('month') ?: null;
        if ($date !== '') {
            $query->whereDate('draw_date', $date);
        } else {
            if ($year) {
                $query->whereYear('draw_date', $year);
            }
            if ($month && $month >= 1 && $month <= 12) {
                $query->whereMonth('draw_date', $month);
            }
        }

        if ($from = $request->get('from')) {
            $query->whereDate('draw_date', '>=', $from);
        }
        if ($to = $request->get('to')) {
            $query->whereDate('draw_date', '<=', $to);
        }

        if ($search = trim((string) $request->get('q', $request->get('search', '')))) {
            $like = "%{$search}%";
            $query->where(function ($q) use ($like, $search) {
                $q->where('draw_code', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhere('payment_method', 'like', $like)
                    ->orWhereDate('draw_date', $search)
                    ->orWhereRaw('CAST(amount AS CHAR) LIKE ?', [$like])
                    ->orWhereHas('creator', function ($u) use ($like) {
                        $u->where('name', 'like', $like)
                            ->orWhere('staff_code', 'like', $like);
                    });
            });
        }

        $paginator = $query->paginate($perPage);

        $availableYears = OwnerDraw::query()
            ->where('status', 'posted')
            ->whereNotNull('draw_date')
            ->selectRaw('DISTINCT YEAR(draw_date) as y')
            ->orderByDesc('y')
            ->pluck('y')
            ->filter()
            ->map(fn ($y) => (int) $y)
            ->values()
            ->all();

        return response()->json([
            'data' => collect($paginator->items())->map(fn (OwnerDraw $e) => $this->payload($e)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'available_years' => $availableYears,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $slug = $request->user()?->loadMissing('role')->role?->slug ?? '';
        if ($slug !== 'finance') {
            return response()->json(['message' => 'Only finance can record owner draws.'], 403);
        }

        $data = $request->validate([
            'draw_date' => ['nullable', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'notes' => ['required', 'string', 'min:3', 'max:100'],
            'payment_method' => ['nullable', Rule::in(['cash', 'bank', 'jazzcash', 'easypaisa', 'other'])],
        ]);

        $entry = OwnerDraw::query()->create([
            'draw_code' => $this->nextCode(),
            'draw_date' => $data['draw_date'] ?? now()->toDateString(),
            'amount' => $data['amount'],
            'notes' => trim((string) $data['notes']),
            'payment_method' => $data['payment_method'] ?? 'cash',
            'status' => 'posted',
            'created_by' => $request->user()->id,
        ])->load('creator:id,name,staff_code');

        Audit::log(
            'owner_draw.create',
            'billing',
            'owner_draw',
            $entry->id,
            "Owner draw {$entry->draw_code}"
        );

        return response()->json([
            'message' => 'Owner draw recorded',
            'data' => $this->payload($entry),
        ], 201);
    }

    public function void(Request $request, OwnerDraw $ownerDraw): JsonResponse
    {
        return response()->json([
            'message' => 'Owner draws cannot be voided once recorded.',
        ], 403);
    }

    private function payload(OwnerDraw $entry): array
    {
        return [
            'id' => $entry->id,
            'draw_code' => $entry->draw_code,
            'draw_date' => $entry->draw_date?->format('Y-m-d'),
            'amount' => $entry->amount,
            'notes' => $entry->notes,
            'payment_method' => $entry->payment_method,
            'status' => $entry->status,
            'void_reason' => $entry->void_reason,
            'entered_by' => $entry->creator?->name,
            'entered_by_code' => $entry->creator?->staff_code,
            'entered_by_id' => $entry->created_by,
            'created_at' => optional($entry->created_at)->toDateTimeString(),
            'created_at_label' => optional($entry->created_at)?->format('d M Y, h:i a'),
        ];
    }

    private function nextCode(): string
    {
        $year = now()->format('Y');
        $prefix = "OD-{$year}-";
        $latest = OwnerDraw::query()
            ->where('draw_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('draw_code');

        $next = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
