<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('roles')->get(['id', 'slug', 'modules']);
        foreach ($roles as $role) {
            if (in_array($role->slug, ['security-guard', 'cleaner'], true)) {
                continue;
            }
            $modules = json_decode($role->modules ?: '[]', true);
            if (! is_array($modules)) {
                $modules = [];
            }
            if (in_array('monthly-report', $modules, true)) {
                continue;
            }
            $modules[] = 'monthly-report';
            DB::table('roles')->where('id', $role->id)->update([
                'modules' => json_encode(array_values($modules)),
            ]);
        }
    }

    public function down(): void
    {
        $roles = DB::table('roles')->get(['id', 'modules']);
        foreach ($roles as $role) {
            $modules = json_decode($role->modules ?: '[]', true);
            if (! is_array($modules)) {
                continue;
            }
            $modules = array_values(array_filter($modules, fn ($m) => $m !== 'monthly-report'));
            DB::table('roles')->where('id', $role->id)->update([
                'modules' => json_encode($modules),
            ]);
        }
    }
};
