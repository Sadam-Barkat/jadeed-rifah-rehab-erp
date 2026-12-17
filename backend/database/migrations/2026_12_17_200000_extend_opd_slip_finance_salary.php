<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('opd_slips', function (Blueprint $table) {
            $table->decimal('fee_amount', 12, 2)->nullable()->after('doctor_name');
            $table->decimal('doctor_share', 12, 2)->nullable()->after('fee_amount');
            $table->decimal('hospital_share', 12, 2)->nullable()->after('doctor_share');
            $table->unsignedBigInteger('invoice_id')->nullable()->after('hospital_share');
            $table->unsignedBigInteger('payment_id')->nullable()->after('invoice_id');
            $table->timestamp('doctor_done_at')->nullable()->after('done_at');
            $table->timestamp('invoiced_at')->nullable()->after('doctor_done_at');
            $table->timestamp('paid_at_opd')->nullable()->after('invoiced_at');
        });

        Schema::table('opd_slips', function (Blueprint $table) {
            $table->foreign('invoice_id')->references('id')->on('invoices')->nullOnDelete();
            $table->foreign('payment_id')->references('id')->on('payments')->nullOnDelete();
        });

        DB::table('opd_slips')->where('status', 'done')->update(['status' => 'assigned']);

        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('opd_slip_id')->nullable()->after('plan_extension_id');
            $table->string('guest_name')->nullable()->after('notes');
            $table->string('guest_phone', 30)->nullable()->after('guest_name');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreign('opd_slip_id')->references('id')->on('opd_slips')->nullOnDelete();
        });

        DB::statement('ALTER TABLE invoices MODIFY admission_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE invoices MODIFY patient_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE payments MODIFY patient_id BIGINT UNSIGNED NULL');

        Schema::table('salary_slips', function (Blueprint $table) {
            $table->decimal('opd_earnings', 12, 2)->default(0)->after('allowances');
        });
    }

    public function down(): void
    {
        Schema::table('salary_slips', function (Blueprint $table) {
            $table->dropColumn('opd_earnings');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign(['opd_slip_id']);
            $table->dropColumn(['opd_slip_id', 'guest_name', 'guest_phone']);
        });

        Schema::table('opd_slips', function (Blueprint $table) {
            $table->dropForeign(['invoice_id']);
            $table->dropForeign(['payment_id']);
            $table->dropColumn([
                'fee_amount',
                'doctor_share',
                'hospital_share',
                'invoice_id',
                'payment_id',
                'doctor_done_at',
                'invoiced_at',
                'paid_at_opd',
            ]);
        });

        DB::table('opd_slips')->where('status', 'assigned')->update(['status' => 'done']);
    }
};
