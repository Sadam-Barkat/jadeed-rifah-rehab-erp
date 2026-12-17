<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $role = Role::query()->where('slug', 'admin')->first();
        if (! $role) {
            return;
        }

        $modules = collect($role->modules ?? []);
        if (! $modules->contains('admin-gate-pass')) {
            $modules->push('admin-gate-pass');
            $role->update(['modules' => $modules->values()->all()]);
        }
    }

    public function down(): void
    {
        $role = Role::query()->where('slug', 'admin')->first();
        if (! $role) {
            return;
        }

        $modules = collect($role->modules ?? [])->reject(fn ($m) => $m === 'admin-gate-pass')->values()->all();
        $role->update(['modules' => $modules]);
    }
};
