<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CanteenItem;
use App\Models\CanteenMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CanteenItemController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 50), 1), 100);

        $query = CanteenItem::query()->with('creator:id,name,staff_code')->latest();

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }
        if ($category = $request->get('category')) {
            $query->where('category', $category);
        }
        if ($search = trim((string) $request->get('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('item_code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (CanteenItem $item) => $this->payload($item)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'categories' => $this->categoryOptions(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:60'],
            'unit' => ['nullable', 'string', 'max:30'],
            'stock_qty' => ['nullable', 'numeric', 'min:0'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'reorder_level' => ['nullable', 'integer', 'min:0'],
            'supplier' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string'],
        ]);

        $opening = (float) ($data['stock_qty'] ?? 0);

        $item = DB::transaction(function () use ($request, $data, $opening) {
            $item = CanteenItem::query()->create([
                'item_code' => $this->nextCode(),
                'name' => $data['name'],
                'category' => CanteenItem::normalizeCategory($data['category'] ?? 'snacks'),
                'unit' => $data['unit'] ?? 'pcs',
                'stock_qty' => $opening,
                'unit_price' => $data['unit_price'] ?? 0,
                'reorder_level' => $data['reorder_level'] ?? 10,
                'status' => 'active',
                'created_by' => $request->user()->id,
            ]);

            if ($opening > 0) {
                CanteenMovement::query()->create([
                    'movement_code' => $this->nextMovementCode(),
                    'canteen_item_id' => $item->id,
                    'type' => 'in',
                    'quantity' => $opening,
                    'unit_cost' => $data['unit_price'] ?? 0,
                    'supplier' => $data['supplier'] ?? null,
                    'notes' => $data['notes'] ?? 'Opening stock',
                    'moved_at' => now(),
                    'created_by' => $request->user()->id,
                ]);
            }

            return $item->load('creator:id,name,staff_code');
        });

        return response()->json([
            'message' => 'Canteen item added',
            'data' => $this->payload($item),
        ], 201);
    }

    public function receive(Request $request): JsonResponse
    {
        $data = $request->validate([
            'canteen_item_id' => ['required', 'exists:canteen_items,id'],
            'quantity' => ['required', 'numeric', 'min:0.01'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'supplier' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string'],
            'moved_at' => ['nullable', 'date'],
        ]);

        $movement = DB::transaction(function () use ($request, $data) {
            $item = CanteenItem::query()->lockForUpdate()->findOrFail($data['canteen_item_id']);
            if ($item->status !== 'active') {
                throw new \RuntimeException('Item is inactive.');
            }

            $qty = (float) $data['quantity'];
            $price = array_key_exists('unit_price', $data) && $data['unit_price'] !== null
                ? (float) $data['unit_price']
                : (float) $item->unit_price;

            $item->update([
                'stock_qty' => (float) $item->stock_qty + $qty,
                'unit_price' => $price,
            ]);

            return CanteenMovement::query()->create([
                'movement_code' => $this->nextMovementCode(),
                'canteen_item_id' => $item->id,
                'type' => 'in',
                'quantity' => $qty,
                'unit_cost' => $price,
                'supplier' => $data['supplier'] ?? null,
                'notes' => $data['notes'] ?? 'Stock received',
                'moved_at' => $data['moved_at'] ?? now(),
                'created_by' => $request->user()->id,
            ])->load(['item', 'creator:id,name,staff_code']);
        });

        return response()->json([
            'message' => 'Stock received',
            'data' => [
                'id' => $movement->id,
                'movement_code' => $movement->movement_code,
                'type' => $movement->type,
                'quantity' => $movement->quantity,
                'item' => $movement->item ? $this->payload($movement->item->fresh()) : null,
            ],
        ], 201);
    }

    private function payload(CanteenItem $item): array
    {
        return [
            'id' => $item->id,
            'item_code' => $item->item_code,
            'name' => $item->name,
            'category' => $item->category,
            'category_label' => CanteenItem::categoryLabel($item->category),
            'unit' => $item->unit,
            'stock_qty' => $item->stock_qty,
            'unit_price' => $item->unit_price,
            'reorder_level' => $item->reorder_level,
            'stock_status' => $item->stockStatusLabel(),
            'low_stock' => $item->isLowStock(),
            'status' => $item->status,
            'recorded_by' => $item->creator?->name,
        ];
    }

    private function categoryOptions(): array
    {
        $fromDb = CanteenItem::query()
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->all();

        return collect(CanteenItem::CATEGORIES)
            ->merge($fromDb)
            ->unique()
            ->values()
            ->map(fn (string $key) => [
                'value' => $key,
                'label' => CanteenItem::categoryLabel($key),
            ])
            ->all();
    }

    private function nextCode(): string
    {
        $latest = CanteenItem::query()->orderByDesc('id')->value('item_code');
        $n = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $n = ((int) $m[1]) + 1;
        }

        return 'CAN-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    private function nextMovementCode(): string
    {
        $latest = CanteenMovement::query()->orderByDesc('id')->value('movement_code');
        $n = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $n = ((int) $m[1]) + 1;
        }

        return 'CMV-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }
}
