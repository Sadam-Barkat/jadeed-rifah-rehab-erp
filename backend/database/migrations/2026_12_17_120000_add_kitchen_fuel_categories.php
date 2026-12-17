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
            ['name' => 'Gas', 'category' => 'gas', 'unit' => 'kg'],
            ['name' => 'Petrol', 'category' => 'petrol', 'unit' => 'liter'],
            ['name' => 'Lakri', 'category' => 'lakri', 'unit' => 'kg'],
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
            $exists = DB::table('inventory_items')
                ->where('category', $row['category'])
                ->where('name', $row['name'])
                ->exists();
            if ($exists) {
                continue;
            }

            DB::table('inventory_items')->insert([
                'item_code' => 'INV-'.str_pad((string) $next, 4, '0', STR_PAD_LEFT),
                'name' => $row['name'],
                'category' => $row['category'],
                'unit' => $row['unit'],
                'stock_qty' => 0,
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
        // Keep seeded fuel items — safe no-op.
    }
};
