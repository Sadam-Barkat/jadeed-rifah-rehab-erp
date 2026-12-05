<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $role = DB::table('roles')->where('slug', 'medical-officer')->first();
        if (! $role) {
            return;
        }

        $modules = json_decode($role->modules ?: '[]', true);
        if (! is_array($modules)) {
            $modules = [];
        }
        if (in_array('discharge', $modules, true)) {
            return;
        }

        $modules[] = 'discharge';
        DB::table('roles')->where('id', $role->id)->update([
            'modules' => json_encode(array_values($modules)),
        ]);
    }

    public function down(): void
    {
        $role = DB::table('roles')->where('slug', 'medical-officer')->first();
        if (! $role) {
            return;
        }

        $modules = json_decode($role->modules ?: '[]', true);
        if (! is_array($modules)) {
            return;
        }

        $modules = array_values(array_filter($modules, fn ($m) => $m !== 'discharge'));
        DB::table('roles')->where('id', $role->id)->update([
            'modules' => json_encode($modules),
        ]);
    }
};
