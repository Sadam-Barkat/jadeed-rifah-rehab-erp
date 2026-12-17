<?php

namespace App\Services;

use App\Models\InventoryUsageSlip;
use App\Models\Patient;
use App\Models\PatientCostShare;
use Illuminate\Support\Facades\DB;

class PatientCookCostAllocator
{
    /**
     * Split one kitchen-use slip cost across patients admitted at allocation time.
     * Amounts accumulate on patient_cost_shares so leavers keep only shares from when they were active.
     */
    public function allocateUsageSlip(InventoryUsageSlip $slip, float $totalCost, ?int $createdBy = null): int
    {
        $totalCost = round(max(0, $totalCost), 2);
        if ($totalCost <= 0) {
            return 0;
        }

        $patientIds = Patient::query()
            ->where('status', 'admitted')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $n = count($patientIds);
        if ($n < 1) {
            return 0;
        }

        $base = round($totalCost / $n, 2);
        $allocated = 0.0;
        $occurredAt = $slip->used_at ?? now();

        return (int) DB::transaction(function () use ($patientIds, $n, $base, $totalCost, $slip, $createdBy, $occurredAt, &$allocated) {
            $created = 0;
            foreach ($patientIds as $index => $patientId) {
                $amount = $base;
                if ($index === $n - 1) {
                    $amount = round($totalCost - $allocated, 2);
                }
                $allocated = round($allocated + $amount, 2);

                $row = PatientCostShare::query()->updateOrCreate(
                    [
                        'patient_id' => $patientId,
                        'kind' => PatientCostShare::KIND_COOK_USE,
                        'source_type' => 'inventory_usage_slip',
                        'source_id' => $slip->id,
                    ],
                    [
                        'amount' => $amount,
                        'source_code' => $slip->slip_code,
                        'active_patient_count' => $n,
                        'source_total' => $totalCost,
                        'occurred_at' => $occurredAt,
                        'created_by' => $createdBy,
                    ]
                );
                $created += $row->wasRecentlyCreated ? 1 : 0;
            }

            return $created;
        });
    }
}
