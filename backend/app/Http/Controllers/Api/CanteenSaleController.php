<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CanteenItem;
use App\Models\CanteenMovement;
use App\Models\CanteenSale;
use App\Models\CanteenSaleItem;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CanteenSaleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 30), 1), 100);

        $query = CanteenSale::query()
            ->with(['items.item:id,item_code,name,unit', 'creator:id,name,staff_code', 'patient:id,patient_code,first_name,last_name'])
            ->where('status', 'posted')
            ->latest('sold_at');

        if ($buyerType = $request->get('buyer_type')) {
            $query->where('buyer_type', $buyerType);
        }
        if ($patientId = $request->integer('patient_id')) {
            $query->where('patient_id', $patientId);
        }
        if ($staffUserId = $request->integer('staff_user_id')) {
            $query->where('staff_user_id', $staffUserId);
        }
        if ($paymentStatus = $request->get('payment_status')) {
            $query->where('payment_status', $paymentStatus);
        }
        if ($date = trim((string) $request->get('date', ''))) {
            $query->whereDate('sold_at', $date);
        } else {
            if ($from = $request->get('from')) {
                $query->whereDate('sold_at', '>=', $from);
            }
            if ($to = $request->get('to')) {
                $query->whereDate('sold_at', '<=', $to);
            }
            if ($year = $request->integer('year')) {
                $query->whereYear('sold_at', $year);
            }
            if ($month = $request->integer('month')) {
                $query->whereMonth('sold_at', $month);
            }
        }
        if ($search = trim((string) $request->get('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('sale_code', 'like', "%{$search}%")
                    ->orWhere('buyer_name', 'like', "%{$search}%")
                    ->orWhereHas('items', function ($iq) use ($search) {
                        $iq->where('item_name', 'like', "%{$search}%");
                    });
            });
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (CanteenSale $sale) => $this->payload($sale)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'buyer_type' => ['required', Rule::in(CanteenSale::BUYER_TYPES)],
            'buyer_name' => ['required', 'string', 'max:150'],
            'patient_id' => ['nullable', 'integer', 'exists:patients,id'],
            'staff_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'notes' => ['nullable', 'string'],
            'sold_at' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.canteen_item_id' => ['required', 'integer', 'exists:canteen_items,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        $buyerName = trim($data['buyer_name']);
        $patientId = $data['patient_id'] ?? null;
        $staffUserId = $data['staff_user_id'] ?? null;

        if ($data['buyer_type'] === 'patient' && $patientId) {
            $patient = Patient::query()->find($patientId);
            if (! $patient || $patient->status !== 'admitted') {
                return response()->json(['message' => 'Only admitted patients can be billed in canteen.'], 422);
            }
            $buyerName = trim(($patient->first_name ?? '').' '.($patient->last_name ?? '')) ?: $buyerName;
        }
        if ($data['buyer_type'] === 'staff' && $staffUserId) {
            $staff = User::query()->find($staffUserId);
            if ($staff) {
                $buyerName = $staff->name ?: $buyerName;
            }
        }

        try {
            $sale = DB::transaction(function () use ($request, $data, $buyerName, $patientId, $staffUserId) {
                $lines = [];
                $total = 0.0;

                foreach ($data['items'] as $row) {
                    $item = CanteenItem::query()->lockForUpdate()->findOrFail($row['canteen_item_id']);
                    if ($item->status !== 'active') {
                        throw new \RuntimeException("{$item->name} is inactive.");
                    }
                    $qty = (float) $row['quantity'];
                    if ((float) $item->stock_qty < $qty) {
                        throw new \RuntimeException("Insufficient stock for {$item->name}. Available: {$item->stock_qty}");
                    }
                    $price = array_key_exists('unit_price', $row) && $row['unit_price'] !== null
                        ? (float) $row['unit_price']
                        : (float) $item->unit_price;
                    $lineTotal = round($qty * $price, 2);
                    $total += $lineTotal;

                    $lines[] = compact('item', 'qty', 'price', 'lineTotal');
                }

                $sale = CanteenSale::query()->create([
                    'sale_code' => $this->nextSaleCode(),
                    'buyer_type' => $data['buyer_type'],
                    'buyer_name' => $buyerName,
                    'patient_id' => $data['buyer_type'] === 'patient' ? $patientId : null,
                    'staff_user_id' => $data['buyer_type'] === 'staff' ? $staffUserId : null,
                    'total_amount' => round($total, 2),
                    'sold_at' => $data['sold_at'] ?? now(),
                    'status' => 'posted',
                    'payment_status' => 'unpaid',
                    'paid_amount' => null,
                    'paid_at' => null,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $request->user()->id,
                ]);

                foreach ($lines as $line) {
                    /** @var CanteenItem $item */
                    $item = $line['item'];
                    $qty = $line['qty'];
                    $price = $line['price'];
                    $lineTotal = $line['lineTotal'];

                    CanteenSaleItem::query()->create([
                        'canteen_sale_id' => $sale->id,
                        'canteen_item_id' => $item->id,
                        'item_name' => $item->name,
                        'unit' => $item->unit,
                        'quantity' => $qty,
                        'unit_price' => $price,
                        'line_total' => $lineTotal,
                    ]);

                    $item->update(['stock_qty' => (float) $item->stock_qty - $qty]);

                    CanteenMovement::query()->create([
                        'movement_code' => $this->nextMovementCode(),
                        'canteen_item_id' => $item->id,
                        'type' => 'out',
                        'quantity' => $qty,
                        'unit_cost' => $price,
                        'notes' => 'Sale '.$sale->sale_code.' · '.$buyerName,
                        'moved_at' => $sale->sold_at,
                        'created_by' => $request->user()->id,
                    ]);
                }

                return $sale->load([
                    'items.item:id,item_code,name,unit',
                    'creator:id,name,staff_code',
                    'patient:id,patient_code,first_name,last_name',
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Sale recorded on khata (no payment now)',
            'data' => $this->payload($sale),
        ], 201);
    }

    /** Khata cards: one row per patient/staff with payable totals. */
    public function accounts(Request $request): JsonResponse
    {
        $type = $request->get('buyer_type', 'patient');
        if (! in_array($type, ['patient', 'staff'], true)) {
            return response()->json(['message' => 'buyer_type must be patient or staff.'], 422);
        }

        $search = trim((string) $request->get('search', ''));
        $paymentStatus = trim((string) $request->get('payment_status', ''));
        $sales = CanteenSale::query()
            ->with(['patient:id,patient_code,first_name,last_name', 'staffUser:id,name,staff_code'])
            ->where('status', 'posted')
            ->where('buyer_type', $type)
            ->when($search !== '', function ($q) use ($search) {
                $q->where('buyer_name', 'like', "%{$search}%");
            });
        $this->applyPeriodFilter($sales, $request, 'sold_at');
        $sales = $sales->orderByDesc('sold_at')->get();

        $groups = [];
        foreach ($sales as $sale) {
            $key = $type === 'patient'
                ? 'p:'.($sale->patient_id ?: 'name:'.mb_strtolower($sale->buyer_name))
                : 's:'.($sale->staff_user_id ?: 'name:'.mb_strtolower($sale->buyer_name));

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'buyer_type' => $type,
                    'patient_id' => $sale->patient_id,
                    'staff_user_id' => $sale->staff_user_id,
                    'buyer_name' => $sale->buyer_name,
                    'code' => $type === 'patient'
                        ? ($sale->patient?->patient_code ?: null)
                        : ($sale->staffUser?->staff_code ?: null),
                    'sales_count' => 0,
                    'total_amount' => 0.0,
                    'paid_amount' => 0.0,
                    'payable_amount' => 0.0,
                ];
            }

            $groups[$key]['sales_count']++;
            $groups[$key]['total_amount'] += (float) $sale->total_amount;
            if ($sale->payment_status === 'paid') {
                $groups[$key]['paid_amount'] += (float) ($sale->paid_amount ?? $sale->total_amount);
            } else {
                $groups[$key]['payable_amount'] += (float) $sale->total_amount;
            }
        }

        // Paid = fully settled (no remaining due). Unpaid = any open balance.
        $rows = collect($groups)
            ->map(function (array $row) {
                $row['total_amount'] = round($row['total_amount'], 2);
                $row['paid_amount'] = round($row['paid_amount'], 2);
                $row['payable_amount'] = round($row['payable_amount'], 2);
                $row['is_fully_paid'] = $row['payable_amount'] <= 0;

                return $row;
            })
            ->when($paymentStatus === 'unpaid', fn ($c) => $c->filter(fn ($r) => $r['payable_amount'] > 0))
            ->when($paymentStatus === 'paid', fn ($c) => $c->filter(fn ($r) => $r['payable_amount'] <= 0))
            ->sortByDesc('payable_amount')
            ->values()
            ->all();

        return response()->json(['data' => $rows]);
    }

    public function summary(Request $request): JsonResponse
    {
        $sales = CanteenSale::query()->where('status', 'posted');
        $this->applyPeriodFilter($sales, $request, 'sold_at');

        $salesTotal = (float) (clone $sales)->sum('total_amount');
        $paidTotal = (float) (clone $sales)->where('payment_status', 'paid')->sum(DB::raw('COALESCE(paid_amount, total_amount)'));
        $payableTotal = (float) (clone $sales)->where('payment_status', 'unpaid')->sum('total_amount');

        $stockQuery = CanteenMovement::query()->where('type', 'in');
        $this->applyPeriodFilter($stockQuery, $request, 'moved_at');
        $stockCost = (float) $stockQuery
            ->selectRaw('COALESCE(SUM(quantity * COALESCE(unit_cost, 0)), 0) as c')
            ->value('c');

        $years = CanteenSale::query()
            ->where('status', 'posted')
            ->whereNotNull('sold_at')
            ->selectRaw('DISTINCT YEAR(sold_at) as y')
            ->orderByDesc('y')
            ->pluck('y')
            ->filter()
            ->map(fn ($y) => (int) $y)
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'stock_cost' => round($stockCost, 2),
                'sales_total' => round($salesTotal, 2),
                'paid_total' => round($paidTotal, 2),
                'payable_total' => round($payableTotal, 2),
                'available_years' => $years,
            ],
        ]);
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

    public function pay(CanteenSale $canteenSale): JsonResponse
    {
        if ($canteenSale->status !== 'posted') {
            return response()->json(['message' => 'Sale is not active.'], 422);
        }
        if ($canteenSale->payment_status === 'paid') {
            return response()->json(['message' => 'Already paid.', 'data' => $this->payload($canteenSale->load(['items', 'creator', 'patient']))], 200);
        }

        $canteenSale->update([
            'payment_status' => 'paid',
            'paid_amount' => $canteenSale->total_amount,
            'paid_at' => now(),
        ]);

        return response()->json([
            'message' => 'Marked as paid',
            'data' => $this->payload($canteenSale->fresh()->load(['items.item', 'creator:id,name,staff_code', 'patient:id,patient_code,first_name,last_name'])),
        ]);
    }

    public function payAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'buyer_type' => ['required', Rule::in(['patient', 'staff'])],
            'patient_id' => ['nullable', 'integer', 'exists:patients,id'],
            'staff_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'buyer_name' => ['nullable', 'string', 'max:150'],
        ]);

        $query = CanteenSale::query()
            ->where('status', 'posted')
            ->where('payment_status', 'unpaid')
            ->where('buyer_type', $data['buyer_type']);

        if ($data['buyer_type'] === 'patient') {
            if (! empty($data['patient_id'])) {
                $query->where('patient_id', $data['patient_id']);
            } elseif (! empty($data['buyer_name'])) {
                $query->where('buyer_name', $data['buyer_name'])->whereNull('patient_id');
            } else {
                return response()->json(['message' => 'patient_id is required.'], 422);
            }
        } else {
            if (! empty($data['staff_user_id'])) {
                $query->where('staff_user_id', $data['staff_user_id']);
            } elseif (! empty($data['buyer_name'])) {
                $query->where('buyer_name', $data['buyer_name'])->whereNull('staff_user_id');
            } else {
                return response()->json(['message' => 'staff_user_id is required.'], 422);
            }
        }

        $count = 0;
        $amount = 0.0;
        DB::transaction(function () use ($query, &$count, &$amount) {
            $rows = $query->lockForUpdate()->get();
            foreach ($rows as $sale) {
                $sale->update([
                    'payment_status' => 'paid',
                    'paid_amount' => $sale->total_amount,
                    'paid_at' => now(),
                ]);
                $count++;
                $amount += (float) $sale->total_amount;
            }
        });

        return response()->json([
            'message' => $count ? "Marked {$count} sale(s) as paid" : 'Nothing payable',
            'data' => [
                'paid_count' => $count,
                'paid_amount' => round($amount, 2),
            ],
        ]);
    }

    /** Buyers directory helpers for POS. */
    public function buyers(Request $request): JsonResponse
    {
        $type = $request->get('type', 'patient');
        $search = trim((string) $request->get('search', ''));

        if ($type === 'staff') {
            $query = User::query()
                ->with('role:id,name,slug')
                ->where('is_active', true)
                ->orderBy('name');
            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('staff_code', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            }
            $rows = $query->limit(100)->get()->map(fn (User $u) => [
                'id' => $u->id,
                'label' => trim(($u->name ?: 'Staff').($u->staff_code ? ' · '.$u->staff_code : '')),
                'name' => $u->name,
            ]);

            return response()->json(['data' => $rows]);
        }

        $query = Patient::query()
            ->where('status', 'admitted')
            ->orderByDesc('id');
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('patient_code', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$search}%"]);
            });
        }
        $rows = $query->limit(100)->get()->map(fn (Patient $p) => [
            'id' => $p->id,
            'label' => trim(($p->full_name ?: 'Patient').($p->patient_code ? ' · '.$p->patient_code : '')),
            'name' => $p->full_name,
        ]);

        return response()->json(['data' => $rows]);
    }

    private function payload(CanteenSale $sale): array
    {
        return [
            'id' => $sale->id,
            'sale_code' => $sale->sale_code,
            'buyer_type' => $sale->buyer_type,
            'buyer_name' => $sale->buyer_name,
            'patient_id' => $sale->patient_id,
            'staff_user_id' => $sale->staff_user_id,
            'patient_code' => $sale->patient?->patient_code,
            'total_amount' => $sale->total_amount,
            'sold_at' => $sale->sold_at?->toDateTimeString(),
            'status' => $sale->status,
            'payment_status' => $sale->payment_status ?: 'unpaid',
            'paid_amount' => $sale->paid_amount,
            'paid_at' => $sale->paid_at?->toDateTimeString(),
            'notes' => $sale->notes,
            'recorded_by' => $sale->creator?->name,
            'items' => $sale->items->map(fn (CanteenSaleItem $line) => [
                'id' => $line->id,
                'canteen_item_id' => $line->canteen_item_id,
                'item_name' => $line->item_name,
                'item_code' => $line->item?->item_code,
                'unit' => $line->unit,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'line_total' => $line->line_total,
            ])->values()->all(),
        ];
    }

    private function nextSaleCode(): string
    {
        $latest = CanteenSale::query()->orderByDesc('id')->value('sale_code');
        $n = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $n = ((int) $m[1]) + 1;
        }

        return 'CSL-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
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
