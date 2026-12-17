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
        if (! $modules->contains('admin-opd-slip')) {
            $modules->push('admin-opd-slip');
            $role->update(['modules' => $modules->values()->all()]);
        }
    }

    public function down(): void
    {
        $role = Role::query()->where('slug', 'admin')->first();
        if (! $role) {
            return;
        }

        $modules = collect($role->modules ?? [])->reject(fn ($m) => $m === 'admin-opd-slip')->values()->all();
        $role->update(['modules' => $modules]);
    }
};
