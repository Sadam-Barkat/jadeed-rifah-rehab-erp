<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_extensions', function (Blueprint $table) {
            $table->id();
            $table->string('extension_code', 30)->unique();
            $table->foreignId('admission_id')->constrained('admissions')->restrictOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('fee_package_id')->nullable()->constrained('fee_packages')->nullOnDelete();
            $table->unsignedSmallInteger('from_program_days');
            $table->unsignedSmallInteger('add_program_days');
            $table->unsignedSmallInteger('to_program_days');
            $table->string('package_name');
            $table->decimal('amount', 12, 2);
            $table->enum('status', ['pending', 'approved', 'rejected', 'invoiced'])->default('pending')->index();
            $table->text('notes')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();

            $table->index('admission_id');
            $table->index('patient_id');
        });

        Schema::table('invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('invoices', 'plan_extension_id')) {
                $table->foreignId('plan_extension_id')
                    ->nullable()
                    ->after('fee_plan_id')
                    ->constrained('plan_extensions')
                    ->nullOnDelete();
            }
        });

        Schema::table('fee_plans', function (Blueprint $table) {
            if (! Schema::hasColumn('fee_plans', 'plan_extension_id')) {
                $table->foreignId('plan_extension_id')
                    ->nullable()
                    ->after('fee_package_id')
                    ->constrained('plan_extensions')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('fee_plans', function (Blueprint $table) {
            if (Schema::hasColumn('fee_plans', 'plan_extension_id')) {
                $table->dropConstrainedForeignId('plan_extension_id');
            }
        });

        Schema::table('invoices', function (Blueprint $table) {
            if (Schema::hasColumn('invoices', 'plan_extension_id')) {
                $table->dropConstrainedForeignId('plan_extension_id');
            }
        });

        Schema::dropIfExists('plan_extensions');
    }
};
