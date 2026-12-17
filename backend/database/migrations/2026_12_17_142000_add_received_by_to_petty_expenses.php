<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('petty_expenses', function (Blueprint $table) {
            $table->string('received_by', 150)->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('petty_expenses', function (Blueprint $table) {
            $table->dropColumn('received_by');
        });
    }
};
