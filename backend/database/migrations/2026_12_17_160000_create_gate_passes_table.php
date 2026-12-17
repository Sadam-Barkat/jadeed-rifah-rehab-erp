<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gate_passes', function (Blueprint $table) {
            $table->id();
            $table->string('pass_code', 32)->unique();
            $table->string('person_type', 16); // staff | other
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('person_name');
            $table->string('attendance_code', 4)->nullable();
            $table->string('staff_code', 32)->nullable();
            $table->string('role_name', 80)->nullable();
            $table->string('purpose')->nullable();
            $table->string('destination')->nullable();
            $table->string('vehicle_no', 40)->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('status', 20)->default('pending'); // pending | issued | completed | void
            $table->string('exit_photo_path')->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'generated_at']);
            $table->index(['generated_at']);
            $table->index(['person_name']);
            $table->index(['attendance_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gate_passes');
    }
};
