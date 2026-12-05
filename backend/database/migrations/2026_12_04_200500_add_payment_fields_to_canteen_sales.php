<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('canteen_sales', function (Blueprint $table) {
            $table->string('payment_status', 20)->default('unpaid')->after('status');
            $table->decimal('paid_amount', 12, 2)->nullable()->after('payment_status');
            $table->dateTime('paid_at')->nullable()->after('paid_amount');
            $table->index('payment_status');
        });
    }

    public function down(): void
    {
        Schema::table('canteen_sales', function (Blueprint $table) {
            $table->dropIndex(['payment_status']);
            $table->dropColumn(['payment_status', 'paid_amount', 'paid_at']);
        });
    }
};
