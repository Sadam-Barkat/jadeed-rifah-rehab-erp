<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MedicineDispense;
use App\Models\Patient;
use App\Models\PatientCostShare;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientCostController extends Controller
{
    /**
     * Admin: per-patient medicine cost + accumulated cook-use shares.
     * Cook share is allocated when kitchen use is entered (active patients at that moment).
     */
    public function index(Request $request): JsonResponse
    {
        if (($request->user()?->role?->slug ?? '') !== 'admin') {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        [$from, $to] = $this->resolveRange($request);

        $patients = Patient::query()
            ->where('status', 'admitted')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'patient_code', 'first_name', 'last_name']);

        $activeCount = $patients->count();
        $patientIds = $patients->pluck('id')->all();

        $medicineByPatient = MedicineDispense::query()
            ->where('medicine_dispenses.status', 'dispensed')
            ->whereBetween('medicine_dispenses.dispensed_at', [$from, $to])
            ->when($patientIds !== [], fn ($q) => $q->whereIn('medicine_dispenses.patient_id', $patientIds))
            ->join('medicines', 'medicines.id', '=', 'medicine_dispenses.medicine_id')
            ->selectRaw(
                'medicine_dispenses.patient_id as patient_id,
                 COALESCE(SUM(medicine_dispenses.quantity * COALESCE(medicines.unit_price, 0)), 0) as total'
            )
            ->groupBy('medicine_dispenses.patient_id')
            ->pluck('total', 'patient_id');

        $cookByPatient = PatientCostShare::query()
            ->where('kind', PatientCostShare::KIND_COOK_USE)
            ->whereBetween('occurred_at', [$from, $to])
            ->when($patientIds !== [], fn ($q) => $q->whereIn('patient_id', $patientIds))
            ->selectRaw('patient_id, COALESCE(SUM(amount), 0) as total')
            ->groupBy('patient_id')
            ->pluck('total', 'patient_id');

        $cookTotal = round((float) PatientCostShare::query()
            ->where('kind', PatientCostShare::KIND_COOK_USE)
            ->whereBetween('occurred_at', [$from, $to])
            ->sum('amount'), 2);

        $rows = $patients->map(function (Patient $p) use ($medicineByPatient, $cookByPatient) {
            $medicineCost = round((float) ($medicineByPatient[$p->id] ?? 0), 2);
            $cookCost = round((float) ($cookByPatient[$p->id] ?? 0), 2);
            $total = round($medicineCost + $cookCost, 2);

            return [
                'id' => $p->id,
                'patient_code' => $p->patient_code,
                'full_name' => $p->full_name,
                'medicine_cost' => $medicineCost,
                'cook_cost' => $cookCost,
                'total_cost' => $total,
            ];
        })->values()->all();

        $years = collect(range((int) now()->year - 2, (int) now()->year + 1))->values()->all();

        return response()->json([
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'active_patient_count' => $activeCount,
                'total_cook_spend' => $cookTotal,
                'patients' => $rows,
            ],
            'meta' => [
                'available_years' => $years,
            ],
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function resolveRange(Request $request): array
    {
        $dateRaw = trim((string) $request->get('date', ''));
        if ($dateRaw !== '') {
            try {
                $day = Carbon::parse($dateRaw)->startOfDay();

                return [$day->copy(), $day->copy()->endOfDay()];
            } catch (\Throwable) {
                // fall through
            }
        }

        $yearRaw = strtolower(trim((string) $request->get('year', '')));
        $monthRaw = strtolower(trim((string) $request->get('month', '')));

        $year = (int) now()->year;
        if ($yearRaw !== '' && $yearRaw !== 'all') {
            $y = (int) $yearRaw;
            if ($y >= 2020 && $y <= 2100) {
                $year = $y;
            }
        }

        if ($monthRaw !== '' && $monthRaw !== 'all' && $monthRaw !== 'none') {
            $month = (int) $monthRaw;
            if ($month >= 1 && $month <= 12) {
                $from = Carbon::create($year, $month, 1)->startOfDay();

                return [$from, $from->copy()->endOfMonth()->endOfDay()];
            }
        }

        if ($yearRaw === 'all') {
            return [Carbon::create(2020, 1, 1)->startOfDay(), now()->endOfDay()];
        }

        $from = Carbon::create($year, 1, 1)->startOfDay();

        return [$from, $from->copy()->endOfYear()->endOfDay()];
    }
}
