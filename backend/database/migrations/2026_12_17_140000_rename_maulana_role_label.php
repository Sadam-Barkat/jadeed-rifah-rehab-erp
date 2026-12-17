<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('roles')
            ->where('slug', 'maulana')
            ->update(['name' => 'Maulana']);
    }

    public function down(): void
    {
        DB::table('roles')
            ->where('slug', 'maulana')
            ->update(['name' => 'Maulana / Islamic Scholar']);
    }
};
