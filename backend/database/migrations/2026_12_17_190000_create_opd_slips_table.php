<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opd_slips', function (Blueprint $table) {
            $table->id();
            $table->string('slip_code', 32)->unique();
            $table->string('patient_name');
            $table->string('father_name')->nullable();
            $table->string('cnic', 20)->nullable()->index();
            $table->string('phone', 30)->nullable()->index();
            $table->string('notes', 500)->nullable();
            $table->string('status', 20)->default('pending')->index(); // pending | done | void
            $table->foreignId('doctor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('doctor_name')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at_slip')->nullable()->index();
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('done_at')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at_slip']);
            $table->index(['patient_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opd_slips');
    }
};
