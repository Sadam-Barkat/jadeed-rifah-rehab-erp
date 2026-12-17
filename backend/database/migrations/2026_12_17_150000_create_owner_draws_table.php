<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_draws', function (Blueprint $table) {
            $table->id();
            $table->string('draw_code', 30)->unique();
            $table->date('draw_date')->index();
            $table->decimal('amount', 12, 2);
            $table->string('notes', 255)->nullable();
            $table->enum('payment_method', ['cash', 'bank', 'jazzcash', 'easypaisa', 'other'])->default('cash');
            $table->enum('status', ['posted', 'void'])->default('posted')->index();
            $table->string('void_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['draw_date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_draws');
    }
};
