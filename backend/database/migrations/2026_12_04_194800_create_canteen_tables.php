<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('canteen_items', function (Blueprint $table) {
            $table->id();
            $table->string('item_code', 30)->unique();
            $table->string('name');
            $table->string('category', 60)->default('snacks');
            $table->string('unit', 30)->default('pcs');
            $table->decimal('stock_qty', 12, 2)->default(0);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->unsignedInteger('reorder_level')->default(10);
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'category']);
            $table->index('name');
        });

        Schema::create('canteen_movements', function (Blueprint $table) {
            $table->id();
            $table->string('movement_code', 30)->unique();
            $table->foreignId('canteen_item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->string('type', 20); // in | out | adjust
            $table->decimal('quantity', 12, 2);
            $table->decimal('unit_cost', 12, 2)->nullable();
            $table->string('supplier', 150)->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('moved_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['type', 'moved_at']);
        });

        Schema::create('canteen_sales', function (Blueprint $table) {
            $table->id();
            $table->string('sale_code', 30)->unique();
            $table->string('buyer_type', 20)->default('other'); // patient | staff | other
            $table->string('buyer_name');
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('staff_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->dateTime('sold_at');
            $table->string('status', 20)->default('posted'); // posted | void
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['buyer_type', 'sold_at']);
            $table->index('buyer_name');
        });

        Schema::create('canteen_sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('canteen_sale_id')->constrained('canteen_sales')->cascadeOnDelete();
            $table->foreignId('canteen_item_id')->constrained('canteen_items')->restrictOnDelete();
            $table->string('item_name');
            $table->string('unit', 30)->nullable();
            $table->decimal('quantity', 12, 2);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('line_total', 12, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canteen_sale_items');
        Schema::dropIfExists('canteen_sales');
        Schema::dropIfExists('canteen_movements');
        Schema::dropIfExists('canteen_items');
    }
};
