<?php

use App\Models\Admission;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryUsageSlip;
use App\Models\InventoryUsageSlipItem;
use App\Models\Medicine;
use App\Models\MedicineDispense;
use App\Models\Patient;
use App\Models\User;
use App\Services\PatientCookCostAllocator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $adminId = User::query()->whereHas('role', fn ($q) => $q->where('slug', 'admin'))->value('id');

        $demos = [
            ['code' => 'PC-DEMO-01', 'first' => 'Ahmed', 'last' => 'Raza', 'med_qty' => 10, 'med_price' => 45],
            ['code' => 'PC-DEMO-02', 'first' => 'Bilal', 'last' => 'Hussain', 'med_qty' => 6, 'med_price' => 80],
            ['code' => 'PC-DEMO-03', 'first' => 'Usman', 'last' => 'Ali', 'med_qty' => 14, 'med_price' => 35],
        ];

        $patients = [];
        foreach ($demos as $i => $demo) {
            $patient = Patient::query()->firstOrCreate(
                ['patient_code' => $demo['code']],
                [
                    'first_name' => $demo['first'],
                    'last_name' => $demo['last'],
                    'gender' => 'male',
                    'age' => 28 + $i,
                    'phone' => '0300'.str_pad((string) (1000000 + $i), 7, '0', STR_PAD_LEFT),
                    'status' => 'admitted',
                    'created_by' => $adminId,
                ]
            );
            if ($patient->status !== 'admitted') {
                $patient->update(['status' => 'admitted']);
            }

            $admission = Admission::query()->firstOrCreate(
                ['admission_code' => 'ADM-'.$demo['code']],
                [
                    'patient_id' => $patient->id,
                    'bed_id' => null,
                    'admitted_at' => now()->subDays(5 - $i),
                    'program_days' => 30,
                    'package_name' => 'Demo package',
                    'status' => 'active',
                    'created_by' => $adminId,
                ]
            );
            if ($admission->status !== 'active') {
                $admission->update(['status' => 'active']);
            }

            $patients[] = [
                'patient' => $patient,
                'admission' => $admission,
                'demo' => $demo,
            ];
        }

        $medicine = Medicine::query()->firstOrCreate(
            ['medicine_code' => 'MED-PC-DEMO'],
            [
                'name' => 'Demo Paracetamol',
                'generic_name' => 'Paracetamol',
                'form' => 'tablet',
                'strength' => '500mg',
                'unit' => 'tablet',
                'stock_qty' => 500,
                'reorder_level' => 20,
                'unit_price' => 40,
                'status' => 'active',
                'created_by' => $adminId,
            ]
        );

        foreach ($patients as $row) {
            $code = 'DSP-'.$row['demo']['code'];
            if (MedicineDispense::query()->where('dispense_code', $code)->exists()) {
                continue;
            }
            MedicineDispense::query()->create([
                'dispense_code' => $code,
                'admission_id' => $row['admission']->id,
                'patient_id' => $row['patient']->id,
                'medicine_id' => $medicine->id,
                'quantity' => (int) $row['demo']['med_qty'],
                'dosage' => '1 tablet',
                'frequency' => 'TDS',
                'notes' => 'Demo dispense for patient costs',
                'dispensed_at' => now()->subDays(1),
                'status' => 'dispensed',
                'created_by' => $adminId,
            ]);
            // Reflect demo medicine price used in cost calc for variety
            if ((float) $medicine->unit_price <= 0) {
                $medicine->update(['unit_price' => (float) $row['demo']['med_price']]);
            }
        }
        if ((float) $medicine->unit_price <= 0) {
            $medicine->update(['unit_price' => 40]);
        }

        $items = [
            ['code' => 'KIT-PC-RICE', 'name' => 'Demo Rice', 'category' => 'kitchen', 'unit' => 'kg', 'qty' => 100, 'cost' => 280],
            ['code' => 'KIT-PC-GAS', 'name' => 'Demo Gas', 'category' => 'gas', 'unit' => 'kg', 'qty' => 50, 'cost' => 350],
            ['code' => 'KIT-PC-OIL', 'name' => 'Demo Cooking oil', 'category' => 'kitchen', 'unit' => 'liter', 'qty' => 40, 'cost' => 520],
        ];

        $itemModels = [];
        foreach ($items as $item) {
            $model = InventoryItem::query()->firstOrCreate(
                ['item_code' => $item['code']],
                [
                    'name' => $item['name'],
                    'category' => $item['category'],
                    'unit' => $item['unit'],
                    'stock_qty' => $item['qty'],
                    'reorder_level' => 5,
                    'unit_cost' => $item['cost'],
                    'status' => 'active',
                    'created_by' => $adminId,
                ]
            );
            $model->update([
                'unit_cost' => $item['cost'],
                'stock_qty' => max((float) $model->stock_qty, (float) $item['qty']),
                'status' => 'active',
            ]);
            $itemModels[] = $model;
        }

        $slipCode = 'USE-PC-DEMO-01';
        if (! InventoryUsageSlip::query()->where('slip_code', $slipCode)->exists()) {
            DB::transaction(function () use ($slipCode, $itemModels, $adminId) {
                $usedAt = now()->subHours(6);
                $slip = InventoryUsageSlip::query()->create([
                    'slip_code' => $slipCode,
                    'department' => 'kitchen',
                    'notes' => 'Demo kitchen use for patient costs',
                    'used_at' => $usedAt,
                    'created_by' => $adminId,
                ]);

                $lines = [
                    [$itemModels[0], 5],   // rice 5kg * 280 = 1400
                    [$itemModels[1], 2],   // gas 2kg * 350 = 700
                    [$itemModels[2], 1],   // oil 1L * 520 = 520
                ];
                $slipTotal = 0.0;

                foreach ($lines as [$item, $qty]) {
                    $unitCost = round((float) $item->unit_cost, 2);
                    $slipTotal = round($slipTotal + ($qty * $unitCost), 2);
                    $item->update(['stock_qty' => round(max(0, (float) $item->stock_qty - $qty), 2)]);

                    InventoryUsageSlipItem::query()->create([
                        'usage_slip_id' => $slip->id,
                        'inventory_item_id' => $item->id,
                        'quantity' => $qty,
                        'unit' => $item->unit,
                    ]);

                    InventoryMovement::query()->create([
                        'movement_code' => 'MOV-PC-'.strtoupper(substr(uniqid(), -8)),
                        'inventory_item_id' => $item->id,
                        'type' => 'out',
                        'purpose' => 'kitchen_use',
                        'department' => 'kitchen',
                        'issued_to' => 'Demo cook',
                        'quantity' => $qty,
                        'unit' => $item->unit,
                        'unit_cost' => $unitCost,
                        'reference' => $slip->slip_code,
                        'notes' => 'Demo kitchen use',
                        'moved_at' => $usedAt,
                        'created_by' => $adminId,
                    ]);
                }

                app(PatientCookCostAllocator::class)->allocateUsageSlip($slip, $slipTotal, $adminId);
            });
        }
    }

    public function down(): void
    {
        $codes = ['PC-DEMO-01', 'PC-DEMO-02', 'PC-DEMO-03'];
        $patientIds = Patient::query()->whereIn('patient_code', $codes)->pluck('id');

        if ($patientIds->isNotEmpty()) {
            DB::table('patient_cost_shares')->whereIn('patient_id', $patientIds)->delete();
            MedicineDispense::query()->whereIn('patient_id', $patientIds)->delete();
            Admission::query()->whereIn('patient_id', $patientIds)->delete();
            Patient::query()->whereIn('id', $patientIds)->delete();
        }

        InventoryUsageSlip::query()->where('slip_code', 'USE-PC-DEMO-01')->each(function (InventoryUsageSlip $slip) {
            InventoryMovement::query()->where('reference', $slip->slip_code)->delete();
            InventoryUsageSlipItem::query()->where('usage_slip_id', $slip->id)->delete();
            $slip->delete();
        });
    }
};
