<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_inactive_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('deactivated_at');
            $table->timestamp('reactivated_at')->nullable();
            $table->string('reason')->nullable();
            $table->foreignId('deactivated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reactivated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'reactivated_at']);
            $table->index(['user_id', 'deactivated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_inactive_periods');
    }
};
