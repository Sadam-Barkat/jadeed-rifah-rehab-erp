<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_code', 40)->unique();
            $table->string('department', 30); // pharmacy|inventory|kitchen|canteen
            $table->string('status', 30)->default('draft');
            $table->decimal('estimated_total', 14, 2)->default(0);
            $table->decimal('final_total', 14, 2)->nullable();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('purchase_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('purchase_approved_at')->nullable();
            $table->foreignId('bill_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('bill_confirmed_at')->nullable();
            $table->string('bill_image_path')->nullable();
            $table->text('notes')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->index(['department', 'status']);
            $table->index(['requested_by', 'status']);
        });

        Schema::create('stock_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_request_id')->constrained('stock_requests')->cascadeOnDelete();
            $table->unsignedBigInteger('medicine_id')->nullable();
            $table->unsignedBigInteger('inventory_item_id')->nullable();
            $table->unsignedBigInteger('canteen_item_id')->nullable();
            $table->string('name');
            $table->string('category', 60)->nullable();
            $table->string('unit', 30)->default('pcs');
            $table->string('form', 40)->nullable();
            $table->string('strength', 50)->nullable();
            $table->string('generic_name')->nullable();
            $table->decimal('quantity', 12, 2);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('line_total', 14, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index('stock_request_id');
            $table->foreign('medicine_id')->references('id')->on('medicines')->nullOnDelete();
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items')->nullOnDelete();
            $table->foreign('canteen_item_id')->references('id')->on('canteen_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_request_items');
        Schema::dropIfExists('stock_requests');
    }
};
