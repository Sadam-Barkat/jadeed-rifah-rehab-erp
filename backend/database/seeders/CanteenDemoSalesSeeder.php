<?php

namespace Database\Seeders;

use App\Models\CanteenItem;
use App\Models\CanteenMovement;
use App\Models\CanteenSale;
use App\Models\CanteenSaleItem;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CanteenDemoSalesSeeder extends Seeder
{
    public function run(): void
    {
        $actorId = User::query()->where('email', 'canteen@jadeed.local')->value('id')
            ?? User::query()->value('id');

        $items = CanteenItem::query()->where('status', 'active')->orderBy('id')->get();
        if ($items->isEmpty()) {
            $this->call(CanteenSeeder::class);
            $items = CanteenItem::query()->where('status', 'active')->orderBy('id')->get();
        }
        if ($items->isEmpty() || ! $actorId) {
            return;
        }

        $patients = Patient::query()->orderBy('id')->limit(4)->get();
        $staff = User::query()
            ->where('is_active', true)
            ->where('email', '!=', 'canteen@jadeed.local')
            ->orderBy('id')
            ->limit(3)
            ->get();

        if ($patients->isEmpty() && $staff->isEmpty()) {
            return;
        }

        // Avoid duplicating demo sales if already seeded once.
        if (CanteenSale::query()->where('notes', 'like', 'Demo:%')->exists()) {
            return;
        }

        $scenarios = [];

        foreach ($patients->take(3) as $index => $patient) {
            $name = trim(($patient->first_name ?? '').' '.($patient->last_name ?? '')) ?: 'Patient';
            $scenarios[] = [
                'buyer_type' => 'patient',
                'buyer_name' => $name,
                'patient_id' => $patient->id,
                'staff_user_id' => null,
                'days_ago' => [1, 2, 4][$index] ?? 1,
                'paid' => $index === 0,
                'lines' => [
                    [$items[0]->id, 2],
                    [$items[1]->id ?? $items[0]->id, 1],
                ],
                'notes' => 'Demo: evening snacks',
            ];
            $scenarios[] = [
                'buyer_type' => 'patient',
                'buyer_name' => $name,
                'patient_id' => $patient->id,
                'staff_user_id' => null,
                'days_ago' => [0, 3, 5][$index] ?? 0,
                'paid' => false,
                'lines' => [
                    [$items[3]->id ?? $items[0]->id, 1],
                    [$items[4]->id ?? $items[0]->id, 2],
                ],
                'notes' => 'Demo: drinks',
            ];
        }

        foreach ($staff->take(2) as $index => $user) {
            $scenarios[] = [
                'buyer_type' => 'staff',
                'buyer_name' => $user->name ?: 'Staff',
                'patient_id' => null,
                'staff_user_id' => $user->id,
                'days_ago' => [1, 2][$index] ?? 1,
                'paid' => $index === 1,
                'lines' => [
                    [$items[2]->id ?? $items[0]->id, 1],
                    [$items[5]->id ?? $items[0]->id, 2],
                ],
                'notes' => 'Demo: staff break',
            ];
            $scenarios[] = [
                'buyer_type' => 'staff',
                'buyer_name' => $user->name ?: 'Staff',
                'patient_id' => null,
                'staff_user_id' => $user->id,
                'days_ago' => [0, 3][$index] ?? 0,
                'paid' => false,
                'lines' => [
                    [$items[6]->id ?? $items[0]->id, 1],
                ],
                'notes' => 'Demo: canteen purchase',
            ];
        }

        DB::transaction(function () use ($scenarios, $items, $actorId) {
            foreach ($scenarios as $scenario) {
                $lineRows = [];
                $total = 0.0;

                foreach ($scenario['lines'] as [$itemId, $qty]) {
                    $item = $items->firstWhere('id', $itemId) ?: $items->first();
                    if (! $item) {
                        continue;
                    }
                    $qty = (float) $qty;
                    if ((float) $item->stock_qty < $qty) {
                        // Soft bump stock so demo can post.
                        $item->update(['stock_qty' => (float) $item->stock_qty + $qty + 5]);
                        $item->refresh();
                    }
                    $price = (float) $item->unit_price;
                    $lineTotal = round($qty * $price, 2);
                    $total += $lineTotal;
                    $lineRows[] = compact('item', 'qty', 'price', 'lineTotal');
                }

                if ($lineRows === []) {
                    continue;
                }

                $soldAt = now()->subDays((int) $scenario['days_ago'])->setTime(rand(10, 18), rand(0, 59));
                $paid = (bool) $scenario['paid'];

                $sale = CanteenSale::query()->create([
                    'sale_code' => $this->nextSaleCode(),
                    'buyer_type' => $scenario['buyer_type'],
                    'buyer_name' => $scenario['buyer_name'],
                    'patient_id' => $scenario['patient_id'],
                    'staff_user_id' => $scenario['staff_user_id'],
                    'total_amount' => round($total, 2),
                    'sold_at' => $soldAt,
                    'status' => 'posted',
                    'payment_status' => $paid ? 'paid' : 'unpaid',
                    'paid_amount' => $paid ? round($total, 2) : null,
                    'paid_at' => $paid ? $soldAt->copy()->addHours(2) : null,
                    'notes' => $scenario['notes'],
                    'created_by' => $actorId,
                ]);

                foreach ($lineRows as $line) {
                    /** @var \App\Models\CanteenItem $item */
                    $item = $line['item'];
                    CanteenSaleItem::query()->create([
                        'canteen_sale_id' => $sale->id,
                        'canteen_item_id' => $item->id,
                        'item_name' => $item->name,
                        'unit' => $item->unit,
                        'quantity' => $line['qty'],
                        'unit_price' => $line['price'],
                        'line_total' => $line['lineTotal'],
                    ]);

                    $item->update(['stock_qty' => (float) $item->stock_qty - $line['qty']]);

                    CanteenMovement::query()->create([
                        'movement_code' => $this->nextMovementCode(),
                        'canteen_item_id' => $item->id,
                        'type' => 'out',
                        'quantity' => $line['qty'],
                        'unit_cost' => $line['price'],
                        'notes' => 'Sale '.$sale->sale_code.' · '.$sale->buyer_name,
                        'moved_at' => $soldAt,
                        'created_by' => $actorId,
                    ]);
                }
            }
        });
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
