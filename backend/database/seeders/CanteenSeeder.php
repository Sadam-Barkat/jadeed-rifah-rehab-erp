<?php

namespace Database\Seeders;

use App\Models\CanteenItem;
use App\Models\CanteenMovement;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CanteenSeeder extends Seeder
{
    public function run(): void
    {
        $userId = User::query()->where('email', 'canteen@jadeed.local')->value('id')
            ?? User::query()->value('id');

        $rows = [
            ['name' => 'Biscuits (pack)', 'category' => 'snacks', 'unit' => 'pcs', 'stock_qty' => 40, 'unit_price' => 50],
            ['name' => "Lay's Chips", 'category' => 'snacks', 'unit' => 'pcs', 'stock_qty' => 30, 'unit_price' => 60],
            ['name' => 'Chocolate bar', 'category' => 'snacks', 'unit' => 'pcs', 'stock_qty' => 25, 'unit_price' => 80],
            ['name' => 'Cold drink 500ml', 'category' => 'drinks', 'unit' => 'pcs', 'stock_qty' => 36, 'unit_price' => 90],
            ['name' => 'Mineral water', 'category' => 'drinks', 'unit' => 'pcs', 'stock_qty' => 48, 'unit_price' => 40],
            ['name' => 'Tea cup', 'category' => 'drinks', 'unit' => 'pcs', 'stock_qty' => 100, 'unit_price' => 30],
            ['name' => 'Cigarettes (pack)', 'category' => 'tobacco', 'unit' => 'pcs', 'stock_qty' => 20, 'unit_price' => 450],
            ['name' => 'Simple meal plate', 'category' => 'meals', 'unit' => 'pcs', 'stock_qty' => 15, 'unit_price' => 250],
        ];

        DB::transaction(function () use ($rows, $userId) {
            foreach ($rows as $row) {
                $exists = CanteenItem::query()->where('name', $row['name'])->exists();
                if ($exists) {
                    continue;
                }

                $latest = CanteenItem::query()->orderByDesc('id')->value('item_code');
                $n = 1;
                if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
                    $n = ((int) $m[1]) + 1;
                }
                $code = 'CAN-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);

                $item = CanteenItem::query()->create([
                    'item_code' => $code,
                    'name' => $row['name'],
                    'category' => $row['category'],
                    'unit' => $row['unit'],
                    'stock_qty' => $row['stock_qty'],
                    'unit_price' => $row['unit_price'],
                    'reorder_level' => 10,
                    'status' => 'active',
                    'created_by' => $userId,
                ]);

                $latestM = CanteenMovement::query()->orderByDesc('id')->value('movement_code');
                $mn = 1;
                if ($latestM && preg_match('/(\d+)$/', $latestM, $m)) {
                    $mn = ((int) $m[1]) + 1;
                }

                CanteenMovement::query()->create([
                    'movement_code' => 'CMV-'.str_pad((string) $mn, 5, '0', STR_PAD_LEFT),
                    'canteen_item_id' => $item->id,
                    'type' => 'in',
                    'quantity' => $row['stock_qty'],
                    'unit_cost' => $row['unit_price'],
                    'supplier' => 'Local supplier',
                    'notes' => 'Seed stock',
                    'moved_at' => now(),
                    'created_by' => $userId,
                ]);
            }
        });
    }
}
