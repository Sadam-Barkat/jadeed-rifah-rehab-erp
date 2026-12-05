<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $inactiveIds = DB::table('users')
            ->where('is_active', false)
            ->pluck('id');

        foreach ($inactiveIds as $userId) {
            $hasOpen = DB::table('staff_inactive_periods')
                ->where('user_id', $userId)
                ->whereNull('reactivated_at')
                ->exists();
            if ($hasOpen) {
                continue;
            }

            $updatedAt = DB::table('users')->where('id', $userId)->value('updated_at') ?? now();

            DB::table('staff_inactive_periods')->insert([
                'user_id' => $userId,
                'deactivated_at' => $updatedAt,
                'reactivated_at' => null,
                'reason' => 'Backfilled existing inactive staff',
                'deactivated_by' => null,
                'reactivated_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('staff_inactive_periods')
            ->where('reason', 'Backfilled existing inactive staff')
            ->delete();
    }
};
