<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('inventory_items')) {
            return;
        }

        $defaults = [
            ['name' => 'Rice', 'category' => 'kitchen', 'unit' => 'kg', 'stock_qty' => 50],
            ['name' => 'Cooking oil', 'category' => 'kitchen', 'unit' => 'liter', 'stock_qty' => 20],
            ['name' => 'Flour (Atta)', 'category' => 'kitchen', 'unit' => 'kg', 'stock_qty' => 40],
            ['name' => 'Sugar', 'category' => 'kitchen', 'unit' => 'kg', 'stock_qty' => 15],
            ['name' => 'Tea', 'category' => 'kitchen', 'unit' => 'kg', 'stock_qty' => 8],
            ['name' => 'Salt', 'category' => 'kitchen', 'unit' => 'kg', 'stock_qty' => 10],
            ['name' => 'Daal mash', 'category' => 'kitchen', 'unit' => 'kg', 'stock_qty' => 12],
            ['name' => 'Gas', 'category' => 'gas', 'unit' => 'kg', 'stock_qty' => 30],
            ['name' => 'Petrol', 'category' => 'petrol', 'unit' => 'liter', 'stock_qty' => 25],
            ['name' => 'Lakri', 'category' => 'lakri', 'unit' => 'kg', 'stock_qty' => 100],
        ];

        $next = 1;
        $latest = DB::table('inventory_items')
            ->where('item_code', 'like', 'INV-%')
            ->orderByDesc('id')
            ->value('item_code');
        if ($latest && preg_match('/(\d+)$/', (string) $latest, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        foreach ($defaults as $row) {
            $existing = DB::table('inventory_items')
                ->where('category', $row['category'])
                ->where('name', $row['name'])
                ->first();

            if ($existing) {
                DB::table('inventory_items')->where('id', $existing->id)->update([
                    'unit' => $row['unit'],
                    'stock_qty' => $row['stock_qty'],
                    'reorder_level' => 10,
                    'track_reorder' => true,
                    'status' => 'active',
                    'updated_at' => now(),
                ]);
                continue;
            }

            DB::table('inventory_items')->insert([
                'item_code' => 'INV-'.str_pad((string) $next, 4, '0', STR_PAD_LEFT),
                'name' => $row['name'],
                'category' => $row['category'],
                'unit' => $row['unit'],
                'stock_qty' => $row['stock_qty'],
                'reorder_level' => 10,
                'track_reorder' => true,
                'unit_cost' => 0,
                'status' => 'active',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $next++;
        }
    }

    public function down(): void
    {
        // Keep seeded demo items.
    }
};
