<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryUsageSlip;
use App\Models\InventoryUsageSlipItem;
use App\Models\User;
use App\Services\PatientCookCostAllocator;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryUsageSlipController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->assertCook($request);

        $perPage = min(max((int) $request->integer('per_page', 20), 1), 50);
        $query = InventoryUsageSlip::query()
            ->with([
                'creator:id,name,staff_code',
                'items.item:id,item_code,name,category,unit',
            ])
            ->where('department', 'kitchen')
            ->latest('used_at')
            ->latest('id');

        if ($from = $request->get('from')) {
            $query->whereDate('used_at', '>=', $from);
        }
        if ($to = $request->get('to')) {
            $query->whereDate('used_at', '<=', $to);
        }
        if ($createdBy = $request->integer('created_by')) {
            $query->where('created_by', $createdBy);
        }
        if ($search = trim((string) $request->get('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('slip_code', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('creator', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('items.item', function ($iq) use ($search) {
                        $iq->where('name', 'like', "%{$search}%")
                            ->orWhere('item_code', 'like', "%{$search}%");
                    });
            });
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (InventoryUsageSlip $slip) => $this->payload($slip)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'cooks' => $this->cookOptions(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertCook($request);

        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:255'],
            'used_at' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'integer', 'exists:inventory_items,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
        ]);

        $lines = collect($data['items'])
            ->groupBy(fn ($row) => (int) $row['inventory_item_id'])
            ->map(fn ($group, $itemId) => [
                'inventory_item_id' => (int) $itemId,
                'quantity' => round((float) collect($group)->sum(fn ($r) => (float) $r['quantity']), 2),
            ])
            ->values()
            ->all();

        try {
            $slipTotal = 0.0;
            $slip = DB::transaction(function () use ($request, $data, $lines, &$slipTotal) {
                $usedAt = $data['used_at'] ?? now();
                $actor = $request->user();
                $slip = InventoryUsageSlip::query()->create([
                    'slip_code' => $this->nextCode(),
                    'department' => 'kitchen',
                    'notes' => $data['notes'] ?? null,
                    'used_at' => $usedAt,
                    'created_by' => $actor->id,
                ]);

                foreach ($lines as $line) {
                    $item = InventoryItem::query()->lockForUpdate()->findOrFail($line['inventory_item_id']);

                    if (! InventoryItem::isCookCategory($item->category)) {
                        throw new \RuntimeException('Only kitchen / fuel items can be used here.');
                    }
                    if ($item->status !== 'active') {
                        throw new \RuntimeException("{$item->name} is inactive.");
                    }

                    $qty = (float) $line['quantity'];
                    if (InventoryItem::isCountUnit($item->unit) && floor($qty) !== $qty) {
                        throw new \RuntimeException("Use whole numbers for {$item->unit}.");
                    }

                    $stock = (float) $item->stock_qty;
                    if ($stock < $qty) {
                        throw new \RuntimeException("Insufficient stock for {$item->name}. Available: {$item->stock_qty} {$item->unit}");
                    }

                    $unitCost = round((float) ($item->unit_cost ?? 0), 2);
                    $slipTotal = round($slipTotal + ($qty * $unitCost), 2);

                    $item->update(['stock_qty' => round($stock - $qty, 2)]);

                    InventoryUsageSlipItem::query()->create([
                        'usage_slip_id' => $slip->id,
                        'inventory_item_id' => $item->id,
                        'quantity' => $qty,
                        'unit' => $item->unit,
                    ]);

                    InventoryMovement::query()->create([
                        'movement_code' => $this->nextMovementCode(),
                        'inventory_item_id' => $item->id,
                        'type' => 'out',
                        'purpose' => 'kitchen_use',
                        'department' => 'kitchen',
                        'issued_to' => $actor->name,
                        'quantity' => $qty,
                        'unit' => $item->unit,
                        'unit_cost' => $unitCost,
                        'reference' => $slip->slip_code,
                        'notes' => $data['notes'] ?? null,
                        'moved_at' => $usedAt,
                        'created_by' => $actor->id,
                    ]);
                }

                app(PatientCookCostAllocator::class)->allocateUsageSlip(
                    $slip,
                    $slipTotal,
                    $actor->id
                );

                return $slip->load([
                    'creator:id,name,staff_code',
                    'items.item:id,item_code,name,category,unit',
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        Audit::log(
            'inventory.usage_slip',
            'inventory',
            'inventory_usage_slip',
            $slip->id,
            "Kitchen use slip {$slip->slip_code}"
        );

        return response()->json([
            'message' => 'Use bill saved',
            'data' => $this->payload($slip),
        ], 201);
    }

    public function show(Request $request, InventoryUsageSlip $inventoryUsageSlip): JsonResponse
    {
        $this->assertCook($request);
        if ($inventoryUsageSlip->department !== 'kitchen') {
            return response()->json(['message' => 'Slip not found.'], 404);
        }

        $inventoryUsageSlip->load([
            'creator:id,name,staff_code',
            'items.item:id,item_code,name,category,unit',
        ]);

        return response()->json(['data' => $this->payload($inventoryUsageSlip)]);
    }

    private function assertCook(Request $request): void
    {
        if ($request->user()?->role?->slug !== 'cook') {
            abort(response()->json(['message' => 'Only cook can manage kitchen use bills.'], 403));
        }
    }

    private function payload(InventoryUsageSlip $slip): array
    {
        $items = $slip->items->map(fn (InventoryUsageSlipItem $row) => [
            'id' => $row->id,
            'inventory_item_id' => $row->inventory_item_id,
            'name' => $row->item?->name,
            'item_code' => $row->item?->item_code,
            'category' => $row->item?->category,
            'category_label' => InventoryItem::categoryLabel($row->item?->category),
            'quantity' => $row->quantity,
            'unit' => $row->unit ?: $row->item?->unit,
            'qty_label' => trim(
                rtrim(rtrim(number_format((float) $row->quantity, 2, '.', ''), '0'), '.')
                .' '.($row->unit ?: $row->item?->unit ?: '')
            ),
        ])->values()->all();

        return [
            'id' => $slip->id,
            'slip_code' => $slip->slip_code,
            'department' => $slip->department,
            'notes' => $slip->notes,
            'used_at' => optional($slip->used_at)?->toDateTimeString(),
            'used_at_label' => optional($slip->used_at)?->timezone(config('app.timezone'))->format('d M Y, h:i A'),
            'recorded_by' => $slip->creator?->name,
            'item_count' => count($items),
            'items' => $items,
        ];
    }

    private function nextCode(): string
    {
        $prefix = 'KU-';
        $latest = InventoryUsageSlip::query()
            ->where('slip_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('slip_code');
        $next = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function nextMovementCode(): string
    {
        $prefix = 'IM-';
        $latest = InventoryMovement::query()
            ->where('movement_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('movement_code');
        $next = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function cookOptions(): array
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->where('slug', 'cook'))
            ->orderBy('name')
            ->get(['id', 'name', 'staff_code'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'staff_code' => $u->staff_code,
            ])
            ->values()
            ->all();
    }
}
