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
        if (! $modules->contains('admin-fee-plans')) {
            $modules->push('admin-fee-plans');
            $role->update(['modules' => $modules->values()->all()]);
        }
    }

    public function down(): void
    {
        $role = Role::query()->where('slug', 'admin')->first();
        if (! $role) {
            return;
        }

        $modules = collect($role->modules ?? [])->reject(fn ($m) => $m === 'admin-fee-plans')->values()->all();
        $role->update(['modules' => $modules]);
    }
};
