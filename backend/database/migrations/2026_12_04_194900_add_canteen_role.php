<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

return new class extends Migration
{
    public function up(): void
    {
        $roleId = DB::table('roles')->where('slug', 'canteen')->value('id');
        if (! $roleId) {
            $roleId = DB::table('roles')->insertGetId([
                'slug' => 'canteen',
                'name' => 'Canteen',
                'modules' => json_encode(['canteen', 'monthly-report']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $modules = json_decode(DB::table('roles')->where('id', $roleId)->value('modules') ?: '[]', true);
            if (! is_array($modules)) {
                $modules = [];
            }
            foreach (['canteen', 'monthly-report'] as $mod) {
                if (! in_array($mod, $modules, true)) {
                    $modules[] = $mod;
                }
            }
            DB::table('roles')->where('id', $roleId)->update([
                'name' => 'Canteen',
                'modules' => json_encode(array_values($modules)),
                'updated_at' => now(),
            ]);
        }

        $exists = DB::table('users')->where('email', 'canteen@jadeed.local')->exists();
        if (! $exists) {
            DB::table('users')->insert([
                'staff_code' => 'CAN-0001',
                'name' => 'Canteen Staff',
                'email' => 'canteen@jadeed.local',
                'phone' => '03001110015',
                'password' => Hash::make('Canteen@123'),
                'role_id' => $roleId,
                'is_active' => true,
                'must_change_password' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            DB::table('users')->where('email', 'canteen@jadeed.local')->update([
                'role_id' => $roleId,
                'is_active' => true,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('users')->where('email', 'canteen@jadeed.local')->delete();
        DB::table('roles')->where('slug', 'canteen')->delete();
    }
};
