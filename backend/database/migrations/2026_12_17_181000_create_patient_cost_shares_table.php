<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_cost_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('kind', 32)->default('cook_use')->index();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('source_type', 64)->nullable()->index();
            $table->unsignedBigInteger('source_id')->nullable()->index();
            $table->string('source_code', 40)->nullable();
            $table->unsignedInteger('active_patient_count')->default(0);
            $table->decimal('source_total', 12, 2)->default(0);
            $table->timestamp('occurred_at')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['patient_id', 'kind', 'source_type', 'source_id'], 'patient_cost_shares_unique');
            $table->index(['kind', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_cost_shares');
    }
};
