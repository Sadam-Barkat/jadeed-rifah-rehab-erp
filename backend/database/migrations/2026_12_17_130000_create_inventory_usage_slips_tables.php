<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_usage_slips', function (Blueprint $table) {
            $table->id();
            $table->string('slip_code', 30)->unique();
            $table->string('department', 40)->default('kitchen')->index();
            $table->string('notes', 255)->nullable();
            $table->timestamp('used_at')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('inventory_usage_slip_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usage_slip_id')->constrained('inventory_usage_slips')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->decimal('quantity', 12, 2);
            $table->string('unit', 30)->nullable();
            $table->timestamps();

            $table->index(['usage_slip_id', 'inventory_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_usage_slip_items');
        Schema::dropIfExists('inventory_usage_slips');
    }
};
