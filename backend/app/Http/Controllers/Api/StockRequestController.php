<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CanteenItem;
use App\Models\CanteenMovement;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Medicine;
use App\Models\MedicineMovement;
use App\Models\StockRequest;
use App\Models\StockRequestItem;
use App\Services\AppNotifier;
use App\Support\Audit;
use App\Support\SecureUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StockRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $department = $this->resolveDepartment($request);
        $perPage = min(max((int) $request->integer('per_page', 30), 1), 100);

        $query = StockRequest::query()
            ->with(['requester:id,name,staff_code', 'items'])
            ->latest('id');

        if ($department) {
            $query->where('department', $department);
        }

        if ($status = trim((string) $request->get('status', ''))) {
            if ($status === 'pending') {
                $query->whereIn('status', ['pending_purchase', 'pending_bill']);
            } elseif ($status === 'send_bill') {
                $query->whereIn('status', ['awaiting_bill', 'pending_bill']);
            } else {
                $query->where('status', $status);
            }
        }

        if (! $this->isAdmin($user)) {
            $allowed = $this->allowedDepartments($user);
            $query->whereIn('department', $allowed);
            if (! $request->boolean('all_staff')) {
                $query->where('requested_by', $user->id);
            }
        }

        if ($search = trim((string) $request->get('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('request_code', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('items', fn ($iq) => $iq->where('name', 'like', "%{$search}%"));
            });
        }

        $periodColumn = $this->periodColumnForStatus(trim((string) $request->get('status', '')));
        $this->applyPeriodFilter($query, $request, $periodColumn);

        $yearsQuery = StockRequest::query();
        if ($department) {
            $yearsQuery->where('department', $department);
        }
        if (! $this->isAdmin($user)) {
            $yearsQuery->whereIn('department', $this->allowedDepartments($user))
                ->where('requested_by', $user->id);
        }
        $availableYears = (clone $yearsQuery)
            ->selectRaw('DISTINCT YEAR(COALESCE(bill_confirmed_at, submitted_at, created_at)) as y')
            ->orderByDesc('y')
            ->pluck('y')
            ->filter()
            ->map(fn ($y) => (int) $y)
            ->values()
            ->all();

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (StockRequest $row) => $this->payload($row)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'available_years' => $availableYears,
            ],
        ]);
    }

    public function show(Request $request, StockRequest $stockRequest): JsonResponse
    {
        $this->authorizeView($request, $stockRequest);
        $stockRequest->load([
            'requester:id,name,staff_code',
            'purchaseApprover:id,name,staff_code',
            'billConfirmer:id,name,staff_code',
            'rejector:id,name,staff_code',
            'items',
        ]);

        return response()->json(['data' => $this->payload($stockRequest, true)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'department' => ['required', Rule::in(StockRequest::DEPARTMENTS)],
            'notes' => ['nullable', 'string'],
            'seed' => ['nullable', Rule::in(['low_stock', 'none'])],
            'items' => ['nullable', 'array'],
            'items.*.medicine_id' => ['nullable', 'integer', 'exists:medicines,id'],
            'items.*.inventory_item_id' => ['nullable', 'integer', 'exists:inventory_items,id'],
            'items.*.canteen_item_id' => ['nullable', 'integer', 'exists:canteen_items,id'],
            'items.*.name' => ['nullable', 'string', 'max:255'],
            'items.*.category' => ['nullable', 'string', 'max:60'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.form' => ['nullable', 'string', 'max:40'],
            'items.*.strength' => ['nullable', 'string', 'max:50'],
            'items.*.generic_name' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        $department = $data['department'];
        $this->authorizeDepartment($request, $department);

        $lines = [];
        if (($data['seed'] ?? null) === 'low_stock') {
            $lines = $this->seedLowStockLines($department);
            if ($lines === []) {
                return response()->json(['message' => 'No low or out-of-stock items.'], 422);
            }
        } elseif (! empty($data['items'])) {
            $lines = $this->normalizeIncomingItems($department, $data['items']);
        }

        $requestRow = DB::transaction(function () use ($request, $department, $data, $lines) {
            $existing = StockRequest::query()
                ->where('department', $department)
                ->where('requested_by', $request->user()->id)
                ->where('status', 'draft')
                ->latest('id')
                ->first();

            if ($existing && ($data['seed'] ?? null) === 'low_stock') {
                $this->replaceItems($existing, $lines);
                if (array_key_exists('notes', $data)) {
                    $existing->update(['notes' => $data['notes']]);
                }

                return $existing->fresh(['requester:id,name,staff_code', 'items']);
            }

            $row = $existing ?: StockRequest::query()->create([
                'request_code' => $this->nextRequestCode($department),
                'department' => $department,
                'status' => 'draft',
                'estimated_total' => 0,
                'requested_by' => $request->user()->id,
                'notes' => $data['notes'] ?? null,
            ]);

            if ($existing && array_key_exists('notes', $data)) {
                $row->update(['notes' => $data['notes']]);
            }

            if ($lines !== []) {
                $this->replaceItems($row, $lines);
            }

            return $row->fresh(['requester:id,name,staff_code', 'items']);
        });

        return response()->json([
            'message' => 'Stock request draft created',
            'data' => $this->payload($requestRow, true),
        ], 201);
    }

    public function update(Request $request, StockRequest $stockRequest): JsonResponse
    {
        $this->authorizeOwner($request, $stockRequest);
        if (! $stockRequest->isEditable()) {
            return response()->json(['message' => 'Only draft requests can be edited.'], 422);
        }

        $data = $request->validate([
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.medicine_id' => ['nullable', 'integer', 'exists:medicines,id'],
            'items.*.inventory_item_id' => ['nullable', 'integer', 'exists:inventory_items,id'],
            'items.*.canteen_item_id' => ['nullable', 'integer', 'exists:canteen_items,id'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.category' => ['nullable', 'string', 'max:60'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.form' => ['nullable', 'string', 'max:40'],
            'items.*.strength' => ['nullable', 'string', 'max:50'],
            'items.*.generic_name' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
        ]);

        $lines = $this->normalizeIncomingItems($stockRequest->department, $data['items']);

        $stockRequest = DB::transaction(function () use ($stockRequest, $data, $lines) {
            $stockRequest->update(['notes' => $data['notes'] ?? $stockRequest->notes]);
            $this->replaceItems($stockRequest, $lines);

            return $stockRequest->fresh(['requester:id,name,staff_code', 'items']);
        });

        return response()->json([
            'message' => 'Stock request updated',
            'data' => $this->payload($stockRequest, true),
        ]);
    }

    public function submit(Request $request, StockRequest $stockRequest): JsonResponse
    {
        $this->authorizeOwner($request, $stockRequest);
        if ($stockRequest->status !== 'draft') {
            return response()->json(['message' => 'Only draft requests can be submitted.'], 422);
        }
        if ($stockRequest->items()->count() < 1) {
            return response()->json(['message' => 'Add at least one item before submitting.'], 422);
        }

        $stockRequest->update([
            'status' => 'pending_purchase',
            'submitted_at' => now(),
            'rejection_reason' => null,
            'rejected_by' => null,
            'rejected_at' => null,
        ]);

        $stockRequest->load(['requester:id,name,staff_code', 'items']);
        $dept = StockRequest::departmentLabel($stockRequest->department);
        app(AppNotifier::class)->notifyRoleSlugs(
            ['admin', 'owner'],
            'stock_request.pending_purchase',
            "{$dept} stock request pending",
            "{$stockRequest->request_code} · {$stockRequest->requester?->name} · PKR ".number_format((float) $stockRequest->estimated_total, 0),
            '/app/stock-requests/'.$stockRequest->id,
            ['stock_request_id' => $stockRequest->id, 'department' => $stockRequest->department],
            $request->user()->id,
        );

        Audit::log('stock_request.submit', 'stock-requests', 'stock_request', $stockRequest->id, $stockRequest->request_code.' submitted');

        return response()->json([
            'message' => 'Sent for admin approval',
            'data' => $this->payload($stockRequest, true),
        ]);
    }

    public function approvePurchase(Request $request, StockRequest $stockRequest): JsonResponse
    {
        if (! $this->isAdmin($request->user())) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        if ($stockRequest->status !== 'pending_purchase') {
            return response()->json(['message' => 'Request is not awaiting purchase approval.'], 422);
        }

        $stockRequest->update([
            'status' => 'awaiting_bill',
            'purchase_approved_by' => $request->user()->id,
            'purchase_approved_at' => now(),
        ]);
        $stockRequest->load(['requester:id,name,staff_code', 'items', 'purchaseApprover:id,name,staff_code']);

        app(AppNotifier::class)->notifyUsers(
            [$stockRequest->requested_by],
            'stock_request.purchase_approved',
            'Stock request approved — upload bill',
            "{$stockRequest->request_code} signed & paid. Buy items and upload the bill photo.",
            $this->staffRequestLink($stockRequest),
            ['stock_request_id' => $stockRequest->id, 'department' => $stockRequest->department],
            $request->user()->id,
        );

        Audit::log('stock_request.approve_purchase', 'stock-requests', 'stock_request', $stockRequest->id, $stockRequest->request_code.' purchase approved');

        return response()->json([
            'message' => 'Marked signed & paid',
            'data' => $this->payload($stockRequest, true),
        ]);
    }

    public function uploadBill(Request $request, StockRequest $stockRequest): JsonResponse
    {
        $this->authorizeOwner($request, $stockRequest);
        if ($stockRequest->status !== 'awaiting_bill') {
            return response()->json(['message' => 'Bill can only be uploaded after purchase approval.'], 422);
        }

        $request->validate([
            'bill_image' => SecureUpload::imageRules(true, true),
        ], SecureUpload::maxMessages([
            'bill_image' => 'Bill image',
        ]));

        $path = SecureUpload::storeBillImage($request->file('bill_image'), 'stock-request-bills');
        $stockRequest->update([
            'status' => 'pending_bill',
            'bill_image_path' => $path,
        ]);
        $stockRequest->load(['requester:id,name,staff_code', 'items']);

        $dept = StockRequest::departmentLabel($stockRequest->department);
        app(AppNotifier::class)->notifyRoleSlugs(
            ['admin', 'owner'],
            'stock_request.pending_bill',
            "{$dept} bill pending confirm",
            "{$stockRequest->request_code} · bill uploaded by {$stockRequest->requester?->name}",
            '/app/stock-requests/'.$stockRequest->id,
            ['stock_request_id' => $stockRequest->id, 'department' => $stockRequest->department],
            $request->user()->id,
        );

        Audit::log('stock_request.upload_bill', 'stock-requests', 'stock_request', $stockRequest->id, $stockRequest->request_code.' bill uploaded');

        return response()->json([
            'message' => 'Bill sent for admin confirm',
            'data' => $this->payload($stockRequest, true),
        ]);
    }

    public function confirmBill(Request $request, StockRequest $stockRequest): JsonResponse
    {
        if (! $this->isAdmin($request->user())) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        if ($stockRequest->status !== 'pending_bill') {
            return response()->json(['message' => 'Request is not awaiting bill confirm.'], 422);
        }
        if (! $stockRequest->bill_image_path) {
            return response()->json(['message' => 'Bill image missing.'], 422);
        }

        $stockRequest->load('items');

        DB::transaction(function () use ($request, $stockRequest) {
            $this->postStock($stockRequest);
            $stockRequest->update([
                'status' => 'completed',
                'final_total' => $stockRequest->estimated_total,
                'bill_confirmed_by' => $request->user()->id,
                'bill_confirmed_at' => now(),
            ]);
        });

        $stockRequest->load(['requester:id,name,staff_code', 'items', 'billConfirmer:id,name,staff_code']);

        app(AppNotifier::class)->notifyUsers(
            [$stockRequest->requested_by],
            'stock_request.completed',
            'Stock received into system',
            "{$stockRequest->request_code} confirmed. Stock has been added.",
            $this->staffRequestLink($stockRequest).'&sub=done',
            ['stock_request_id' => $stockRequest->id, 'department' => $stockRequest->department],
            $request->user()->id,
        );

        Audit::log('stock_request.confirm_bill', 'stock-requests', 'stock_request', $stockRequest->id, $stockRequest->request_code.' completed');

        return response()->json([
            'message' => 'Bill confirmed — stock added',
            'data' => $this->payload($stockRequest, true),
        ]);
    }

    public function reject(Request $request, StockRequest $stockRequest): JsonResponse
    {
        if (! $this->isAdmin($request->user())) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        if (! in_array($stockRequest->status, ['pending_purchase', 'pending_bill'], true)) {
            return response()->json(['message' => 'Request cannot be rejected in this status.'], 422);
        }

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $stockRequest->update([
            'status' => 'rejected',
            'rejection_reason' => $data['reason'] ?? null,
            'rejected_by' => $request->user()->id,
            'rejected_at' => now(),
        ]);
        $stockRequest->load(['requester:id,name,staff_code', 'items', 'rejector:id,name,staff_code']);

        app(AppNotifier::class)->notifyUsers(
            [$stockRequest->requested_by],
            'stock_request.rejected',
            'Stock request rejected',
            $stockRequest->request_code.($stockRequest->rejection_reason ? ' · '.$stockRequest->rejection_reason : ''),
            $this->staffRequestLink($stockRequest),
            ['stock_request_id' => $stockRequest->id, 'department' => $stockRequest->department],
            $request->user()->id,
        );

        Audit::log('stock_request.reject', 'stock-requests', 'stock_request', $stockRequest->id, $stockRequest->request_code.' rejected');

        return response()->json([
            'message' => 'Request rejected',
            'data' => $this->payload($stockRequest, true),
        ]);
    }

    private function postStock(StockRequest $stockRequest): void
    {
        $uid = (int) $stockRequest->requested_by;
        $billPath = $stockRequest->bill_image_path;
        $note = 'Stock request '.$stockRequest->request_code;

        foreach ($stockRequest->items as $line) {
            $qty = (float) $line->quantity;
            $price = (float) $line->unit_price;

            if ($stockRequest->department === 'pharmacy') {
                if ($line->medicine_id) {
                    $medicine = Medicine::query()->lockForUpdate()->findOrFail($line->medicine_id);
                    $medicine->update([
                        'stock_qty' => (int) $medicine->stock_qty + (int) round($qty),
                        'unit_price' => $price,
                    ]);
                } else {
                    $medicine = Medicine::query()->create([
                        'medicine_code' => $this->nextMedicineCode(),
                        'name' => $line->name,
                        'generic_name' => $line->generic_name,
                        'category' => Medicine::normalizeCategory($line->category ?: 'other'),
                        'form' => $line->form ?: 'tablet',
                        'strength' => $line->strength,
                        'unit' => $line->unit ?: 'tablet',
                        'stock_qty' => (int) round($qty),
                        'reorder_level' => 10,
                        'unit_price' => $price,
                        'status' => 'active',
                        'created_by' => $uid,
                    ]);
                    $line->update(['medicine_id' => $medicine->id]);
                }

                MedicineMovement::query()->create([
                    'movement_code' => $this->nextMedicineMovementCode(),
                    'medicine_id' => $medicine->id,
                    'type' => 'in',
                    'quantity' => (int) round($qty),
                    'unit_cost' => $price,
                    'bill_image_path' => $billPath,
                    'notes' => $note,
                    'moved_at' => now(),
                    'created_by' => $uid,
                ]);

                continue;
            }

            if (in_array($stockRequest->department, ['inventory', 'kitchen'], true)) {
                $lineCategory = InventoryItem::normalizeCategory($line->category ?: '');
                if ($stockRequest->department === 'kitchen') {
                    $category = InventoryItem::isCookCategory($lineCategory) ? $lineCategory : 'kitchen';
                } else {
                    $category = $lineCategory !== '' ? $lineCategory : 'general';
                    if (InventoryItem::isCookCategory($category)) {
                        $category = 'general';
                    }
                }

                if ($line->inventory_item_id) {
                    $item = InventoryItem::query()->lockForUpdate()->findOrFail($line->inventory_item_id);
                    $item->update([
                        'stock_qty' => round((float) $item->stock_qty + $qty, 2),
                        'unit_cost' => $price,
                        'track_reorder' => true,
                        'reorder_level' => $item->reorder_level ?: InventoryItem::DEFAULT_REORDER_LEVEL,
                    ]);
                } else {
                    $item = InventoryItem::query()->create([
                        'item_code' => $this->nextInventoryCode(),
                        'name' => $line->name,
                        'category' => $category,
                        'unit' => $line->unit ?: 'pcs',
                        'stock_qty' => round($qty, 2),
                        'unit_cost' => $price,
                        'reorder_level' => InventoryItem::DEFAULT_REORDER_LEVEL,
                        'track_reorder' => true,
                        'status' => 'active',
                        'created_by' => $uid,
                    ]);
                    $line->update(['inventory_item_id' => $item->id]);
                }

                InventoryMovement::query()->create([
                    'movement_code' => $this->nextInventoryMovementCode(),
                    'inventory_item_id' => $item->id,
                    'type' => 'in',
                    'purpose' => 'purchase',
                    'department' => $stockRequest->department === 'kitchen' ? 'kitchen' : null,
                    'quantity' => $qty,
                    'unit' => $item->unit,
                    'unit_cost' => $price,
                    'bill_image_path' => $billPath,
                    'notes' => $note,
                    'moved_at' => now(),
                    'created_by' => $uid,
                ]);

                continue;
            }

            // canteen
            if ($line->canteen_item_id) {
                $item = CanteenItem::query()->lockForUpdate()->findOrFail($line->canteen_item_id);
                $item->update([
                    'stock_qty' => round((float) $item->stock_qty + $qty, 2),
                    'unit_price' => $price,
                ]);
            } else {
                $item = CanteenItem::query()->create([
                    'item_code' => $this->nextCanteenCode(),
                    'name' => $line->name,
                    'category' => CanteenItem::normalizeCategory($line->category ?: 'other'),
                    'unit' => $line->unit ?: 'pcs',
                    'stock_qty' => round($qty, 2),
                    'unit_price' => $price,
                    'reorder_level' => 10,
                    'status' => 'active',
                    'created_by' => $uid,
                ]);
                $line->update(['canteen_item_id' => $item->id]);
            }

            CanteenMovement::query()->create([
                'movement_code' => $this->nextCanteenMovementCode(),
                'canteen_item_id' => $item->id,
                'type' => 'in',
                'quantity' => $qty,
                'unit_cost' => $price,
                'notes' => $note,
                'moved_at' => now(),
                'created_by' => $uid,
            ]);
        }
    }

    /** @param  array<int, array<string, mixed>>  $items */
    private function replaceItems(StockRequest $row, array $items): void
    {
        $row->items()->delete();
        $total = 0.0;
        foreach (array_values($items) as $i => $item) {
            $qty = (float) ($item['quantity'] ?? 0);
            $price = (float) ($item['unit_price'] ?? 0);
            $lineTotal = round($qty * $price, 2);
            $total += $lineTotal;
            StockRequestItem::query()->create([
                'stock_request_id' => $row->id,
                'medicine_id' => $item['medicine_id'] ?? null,
                'inventory_item_id' => $item['inventory_item_id'] ?? null,
                'canteen_item_id' => $item['canteen_item_id'] ?? null,
                'name' => $item['name'],
                'category' => $item['category'] ?? null,
                'unit' => $item['unit'] ?? 'pcs',
                'form' => $item['form'] ?? null,
                'strength' => $item['strength'] ?? null,
                'generic_name' => $item['generic_name'] ?? null,
                'quantity' => $qty,
                'unit_price' => $price,
                'line_total' => $lineTotal,
                'sort_order' => $i,
            ]);
        }
        $row->update(['estimated_total' => round($total, 2)]);
    }

    /** @param  array<int, array<string, mixed>>  $items
     *  @return array<int, array<string, mixed>>
     */
    private function normalizeIncomingItems(string $department, array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $medicineId = ! empty($item['medicine_id']) ? (int) $item['medicine_id'] : null;
            $inventoryId = ! empty($item['inventory_item_id']) ? (int) $item['inventory_item_id'] : null;
            $canteenId = ! empty($item['canteen_item_id']) ? (int) $item['canteen_item_id'] : null;

            if ($department === 'pharmacy' && $medicineId) {
                $med = Medicine::query()->find($medicineId);
                if ($med) {
                    $name = $name !== '' ? $name : $med->name;
                    $item['unit'] = $item['unit'] ?? $med->unit;
                    $item['category'] = $item['category'] ?? $med->category;
                    $item['form'] = $item['form'] ?? $med->form;
                    $item['strength'] = $item['strength'] ?? $med->strength;
                    $item['generic_name'] = $item['generic_name'] ?? $med->generic_name;
                    if (! isset($item['unit_price']) || $item['unit_price'] === '' || $item['unit_price'] === null) {
                        $item['unit_price'] = $med->unit_price ?? 0;
                    }
                }
            }
            if (in_array($department, ['inventory', 'kitchen'], true) && $inventoryId) {
                $inv = InventoryItem::query()->find($inventoryId);
                if ($inv) {
                    $name = $name !== '' ? $name : $inv->name;
                    $item['unit'] = $item['unit'] ?? $inv->unit;
                    $item['category'] = $item['category'] ?? $inv->category;
                    if (! isset($item['unit_price']) || $item['unit_price'] === '' || $item['unit_price'] === null) {
                        $item['unit_price'] = $inv->unit_cost ?? 0;
                    }
                }
            }
            if ($department === 'canteen' && $canteenId) {
                $can = CanteenItem::query()->find($canteenId);
                if ($can) {
                    $name = $name !== '' ? $name : $can->name;
                    $item['unit'] = $item['unit'] ?? $can->unit;
                    $item['category'] = $item['category'] ?? $can->category;
                    if (! isset($item['unit_price']) || $item['unit_price'] === '' || $item['unit_price'] === null) {
                        $item['unit_price'] = $can->unit_price ?? 0;
                    }
                }
            }

            if ($name === '') {
                continue;
            }

            $out[] = [
                'medicine_id' => $department === 'pharmacy' ? $medicineId : null,
                'inventory_item_id' => in_array($department, ['inventory', 'kitchen'], true) ? $inventoryId : null,
                'canteen_item_id' => $department === 'canteen' ? $canteenId : null,
                'name' => $name,
                'category' => $item['category'] ?? ($department === 'kitchen' ? 'kitchen' : null),
                'unit' => $item['unit'] ?? 'pcs',
                'form' => $item['form'] ?? null,
                'strength' => $item['strength'] ?? null,
                'generic_name' => $item['generic_name'] ?? null,
                'quantity' => (float) ($item['quantity'] ?? 1),
                'unit_price' => (float) ($item['unit_price'] ?? 0),
            ];
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function seedLowStockLines(string $department): array
    {
        if ($department === 'pharmacy') {
            return Medicine::query()
                ->where('status', 'active')
                ->whereColumn('stock_qty', '<=', 'reorder_level')
                ->orderBy('category')
                ->orderBy('name')
                ->get()
                ->map(fn (Medicine $m) => [
                    'medicine_id' => $m->id,
                    'name' => $m->name,
                    'category' => $m->category,
                    'unit' => $m->unit,
                    'form' => $m->form,
                    'strength' => $m->strength,
                    'generic_name' => $m->generic_name,
                    'quantity' => max(1, (int) $m->reorder_level),
                    'unit_price' => (float) ($m->unit_price ?? 0),
                ])->all();
        }

        if (in_array($department, ['inventory', 'kitchen'], true)) {
            $query = InventoryItem::query()->where('status', 'active');
            if ($department === 'kitchen') {
                $query->whereIn('category', InventoryItem::COOK_CATEGORIES);
            } else {
                $query->where(function ($q) {
                    $q->whereNull('category')->orWhereNotIn('category', InventoryItem::COOK_CATEGORIES);
                });
            }

            return $query->get()
                ->filter(fn (InventoryItem $i) => $i->isLowStock() || (float) $i->stock_qty <= 0)
                ->sortBy([['category', 'asc'], ['name', 'asc']])
                ->values()
                ->map(fn (InventoryItem $i) => [
                    'inventory_item_id' => $i->id,
                    'name' => $i->name,
                    'category' => $i->category,
                    'unit' => $i->unit,
                    'quantity' => max(1, (float) ($i->reorder_level ?: InventoryItem::DEFAULT_REORDER_LEVEL)),
                    'unit_price' => (float) ($i->unit_cost ?? 0),
                ])->all();
        }

        return CanteenItem::query()
            ->where('status', 'active')
            ->orderBy('category')
            ->orderBy('name')
            ->get()
            ->filter(fn (CanteenItem $i) => $i->isLowStock() || (float) $i->stock_qty <= 0)
            ->values()
            ->map(fn (CanteenItem $i) => [
                'canteen_item_id' => $i->id,
                'name' => $i->name,
                'category' => $i->category,
                'unit' => $i->unit,
                'quantity' => max(1, (float) ($i->reorder_level ?: 10)),
                'unit_price' => (float) ($i->unit_price ?? 0),
            ])->all();
    }

    private function payload(StockRequest $row, bool $withItems = false): array
    {
        $data = [
            'id' => $row->id,
            'request_code' => $row->request_code,
            'department' => $row->department,
            'department_label' => StockRequest::departmentLabel($row->department),
            'status' => $row->status,
            'estimated_total' => $row->estimated_total,
            'final_total' => $row->final_total,
            'notes' => $row->notes,
            'rejection_reason' => $row->rejection_reason,
            'requested_by' => $row->requested_by,
            'requested_by_name' => $row->requester?->name,
            'submitted_at' => $row->submitted_at?->toDateTimeString(),
            'purchase_approved_at' => $row->purchase_approved_at?->toDateTimeString(),
            'purchase_approved_by_name' => $row->purchaseApprover?->name,
            'bill_confirmed_at' => $row->bill_confirmed_at?->toDateTimeString(),
            'bill_confirmed_by_name' => $row->billConfirmer?->name,
            'rejected_at' => $row->rejected_at?->toDateTimeString(),
            'bill_image_url' => SecureUpload::url($row->bill_image_path),
            'items_count' => $row->relationLoaded('items') ? $row->items->count() : $row->items()->count(),
            'created_at' => $row->created_at?->toDateTimeString(),
        ];

        if ($withItems || $row->relationLoaded('items')) {
            $data['items'] = $row->items->map(fn (StockRequestItem $line) => [
                'id' => $line->id,
                'medicine_id' => $line->medicine_id,
                'inventory_item_id' => $line->inventory_item_id,
                'canteen_item_id' => $line->canteen_item_id,
                'name' => $line->name,
                'category' => $line->category,
                'unit' => $line->unit,
                'form' => $line->form,
                'strength' => $line->strength,
                'generic_name' => $line->generic_name,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'line_total' => $line->line_total,
                'sort_order' => $line->sort_order,
            ])->values()->all();
        }

        return $data;
    }

    private function resolveDepartment(Request $request): ?string
    {
        $department = trim((string) $request->get('department', ''));
        if ($department !== '' && in_array($department, StockRequest::DEPARTMENTS, true)) {
            return $department;
        }

        return null;
    }

    private function periodColumnForStatus(string $status): string
    {
        return match ($status) {
            'completed' => 'bill_confirmed_at',
            'pending', 'send_bill', 'pending_purchase', 'awaiting_bill', 'pending_bill' => 'submitted_at',
            default => 'created_at',
        };
    }

    private function applyPeriodFilter($query, Request $request, string $column): void
    {
        if ($date = trim((string) $request->get('date', ''))) {
            $query->whereDate($column, $date);

            return;
        }
        if ($year = $request->integer('year')) {
            $query->whereYear($column, $year);
        }
        if ($month = $request->integer('month')) {
            $query->whereMonth($column, $month);
        }
    }

    private function isAdmin($user): bool
    {
        if (! $user) {
            return false;
        }
        $user->loadMissing('role:id,slug,modules');
        $slug = $user->role?->slug;
        $modules = $user->role?->modules ?? [];

        return in_array($slug, ['admin', 'owner'], true)
            || in_array('admin-finance', $modules, true)
            || in_array('admin-inventory', $modules, true)
            || in_array('admin-pharmacy', $modules, true);
    }

    /** @return list<string> */
    private function allowedDepartments($user): array
    {
        if (! $user) {
            return [];
        }
        $user->loadMissing('role:id,slug,modules');
        $modules = $user->role?->modules ?? [];
        $slug = $user->role?->slug;
        if ($slug === 'cook') {
            return ['kitchen'];
        }
        $out = [];
        if (in_array('pharmacy', $modules, true) || in_array($slug, ['dispenser', 'pharmacist'], true)) {
            $out[] = 'pharmacy';
        }
        if (in_array('inventory', $modules, true) || $slug === 'inventory-manager') {
            $out[] = 'inventory';
        }
        if (in_array('canteen', $modules, true) || $slug === 'canteen') {
            $out[] = 'canteen';
        }

        return array_values(array_unique($out));
    }

    private function authorizeDepartment(Request $request, string $department): void
    {
        if ($this->isAdmin($request->user())) {
            return;
        }
        if (! in_array($department, $this->allowedDepartments($request->user()), true)) {
            abort(403, 'Forbidden department.');
        }
    }

    private function authorizeView(Request $request, StockRequest $row): void
    {
        if ($this->isAdmin($request->user())) {
            return;
        }
        $this->authorizeDepartment($request, $row->department);
        if ((int) $row->requested_by !== (int) $request->user()->id) {
            abort(403, 'Forbidden.');
        }
    }

    private function authorizeOwner(Request $request, StockRequest $row): void
    {
        $this->authorizeDepartment($request, $row->department);
        if ($this->isAdmin($request->user())) {
            return;
        }
        if ((int) $row->requested_by !== (int) $request->user()->id) {
            abort(403, 'Forbidden.');
        }
    }

    private function staffRequestLink(StockRequest $row): string
    {
        return match ($row->department) {
            'pharmacy' => '/app/pharmacy?tab=receive&sub=send_bill',
            'kitchen' => '/app/inventory?tab=receive&sub=send_bill',
            'inventory' => '/app/inventory?tab=receive&sub=send_bill',
            'canteen' => '/app/canteen?tab=receive&sub=send_bill',
            default => '/app/stock-requests/'.$row->id,
        };
    }

    private function nextRequestCode(string $department): string
    {
        $prefix = match ($department) {
            'pharmacy' => 'SR-PH',
            'inventory' => 'SR-IN',
            'kitchen' => 'SR-KT',
            'canteen' => 'SR-CN',
            default => 'SR',
        };
        $latest = StockRequest::query()->where('department', $department)->orderByDesc('id')->value('request_code');
        $n = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $n = ((int) $m[1]) + 1;
        }

        return $prefix.'-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    private function nextMedicineCode(): string
    {
        $latest = Medicine::query()->orderByDesc('id')->value('medicine_code');
        $n = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $n = ((int) $m[1]) + 1;
        }

        return 'MED-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    private function nextMedicineMovementCode(): string
    {
        $latest = MedicineMovement::query()->orderByDesc('id')->value('movement_code');
        $n = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $n = ((int) $m[1]) + 1;
        }

        return 'MMV-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }

    private function nextInventoryCode(): string
    {
        $latest = InventoryItem::query()->orderByDesc('id')->value('item_code');
        $n = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $n = ((int) $m[1]) + 1;
        }

        return 'INV-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    private function nextInventoryMovementCode(): string
    {
        $latest = InventoryMovement::query()->orderByDesc('id')->value('movement_code');
        $n = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $n = ((int) $m[1]) + 1;
        }

        return 'IMV-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }

    private function nextCanteenCode(): string
    {
        $latest = CanteenItem::query()->orderByDesc('id')->value('item_code');
        $n = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $n = ((int) $m[1]) + 1;
        }

        return 'CAN-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    private function nextCanteenMovementCode(): string
    {
        $latest = CanteenMovement::query()->orderByDesc('id')->value('movement_code');
        $n = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $n = ((int) $m[1]) + 1;
        }

        return 'CMV-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }
}
