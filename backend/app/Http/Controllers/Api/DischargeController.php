<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admission;
use App\Models\Discharge;
use App\Models\NursingNote;
use App\Models\TreatmentPlan;
use App\Services\AppNotifier;
use App\Support\AdmissionFeeClearance;
use App\Support\Audit;
use App\Support\VitalCondition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DischargeController extends Controller
{
    /** Vitals-style board: condition tabs + pending + discharged. */
    public function board(Request $request): JsonResponse
    {
        $stage = trim((string) $request->get('stage', 'patients'));
        if ($stage === 'normal') {
            $stage = 'patients';
        }
        $allowed = ['patients', 'pending', 'discharged'];
        if (! in_array($stage, $allowed, true)) {
            $stage = 'patients';
        }

        $search = trim((string) $request->get('search', ''));

        $activeAdmitted = Admission::query()
            ->with(['patient', 'bed.room'])
            ->where('status', 'active')
            ->whereHas('patient', fn ($q) => $q->where('status', 'admitted'))
            ->when($search !== '', function ($q) use ($search) {
                $q->whereHas('patient', fn ($pq) => $this->applyPatientSearch($pq, $search));
            })
            ->latest('admitted_at')
            ->limit(200)
            ->get();

        $patientIds = $activeAdmitted->pluck('patient_id')->filter()->unique()->values();
        $latestNotes = NursingNote::query()
            ->whereIn('patient_id', $patientIds)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->get()
            ->unique('patient_id')
            ->keyBy('patient_id');

        // Patients tab = currently admitted patients assessed Normal (same rule as Doctor Vitals).
        $patientRows = [];
        foreach ($activeAdmitted as $admission) {
            $note = $latestNotes->get($admission->patient_id);
            $level = $this->conditionFromNote($note);
            if ($level !== 'normal') {
                continue;
            }
            $row = $this->candidatePayload($admission);
            $row['condition'] = 'normal';
            $row['condition_label'] = 'Normal';
            $row['stage'] = 'patients';
            $patientRows[] = $row;
        }

        $pendingQuery = Admission::query()
            ->with(['patient', 'bed.room'])
            ->where('status', 'active')
            ->whereHas('patient', fn ($q) => $q->where('status', 'discharge_requested'))
            ->when($search !== '', function ($q) use ($search) {
                $q->whereHas('patient', fn ($pq) => $this->applyPatientSearch($pq, $search));
            })
            ->latest('updated_at')
            ->limit(100);

        $pendingRows = $pendingQuery->get()->map(function (Admission $admission) {
            $row = $this->candidatePayload($admission);
            $row['condition'] = 'pending';
            $row['condition_label'] = 'Request pending';
            $row['stage'] = 'pending';

            return $row;
        })->values();

        $doneQuery = Discharge::query()
            ->with(['patient', 'admission.bed.room'])
            ->when($search !== '', function ($q) use ($search) {
                $q->whereHas('patient', fn ($pq) => $this->applyPatientSearch($pq, $search));
            })
            ->latest('discharged_at')
            ->limit(80);

        $doneRows = $doneQuery->get()->map(function (Discharge $d) {
            return [
                'admission_id' => $d->admission_id,
                'discharge_id' => $d->id,
                'discharge_code' => $d->discharge_code,
                'admitted_at_label' => $d->admission?->admitted_at?->format('d M Y'),
                'discharged_at_label' => $d->discharged_at?->format('d M Y'),
                'bed_code' => $d->admission?->bed?->bed_code,
                'room_name' => $d->admission?->bed?->room?->name,
                'patient' => [
                    'id' => $d->patient?->id,
                    'patient_code' => $d->patient?->patient_code,
                    'full_name' => $d->patient?->full_name,
                    'phone' => $d->patient?->phone,
                    'status' => 'discharged',
                ],
                'fee' => [
                    'fee_cleared' => true,
                    'total_fee' => null,
                    'paid_amount' => null,
                    'balance' => 0,
                    'block_reason' => null,
                ],
                'condition' => 'discharged',
                'condition_label' => 'Discharged',
                'stage' => 'discharged',
                'fee_clearance_notes' => $d->fee_clearance_notes,
            ];
        })->values();

        $data = match ($stage) {
            'pending' => $pendingRows,
            'discharged' => $doneRows,
            default => collect($patientRows)->values(),
        };

        return response()->json([
            'data' => $data,
            'meta' => [
                'stage' => $stage,
                'counts' => [
                    'patients' => count($patientRows),
                    'pending' => $pendingRows->count(),
                    'discharged' => $doneRows->count(),
                ],
            ],
        ]);
    }

    public function clearance(Admission $admission): JsonResponse
    {
        $admission->load(['patient', 'bed.room']);
        $row = $this->candidatePayload($admission);
        $row['condition'] = $this->latestConditionForPatient((int) $admission->patient_id);
        $row['condition_label'] = $this->conditionLabel($row['condition']);

        return response()->json(['data' => $row]);
    }

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 20), 1), 50);

        $query = Discharge::query()
            ->with(['patient', 'admission.bed.room'])
            ->latest('discharged_at');

        if ($search = trim((string) $request->get('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('discharge_code', 'like', "%{$search}%")
                    ->orWhereHas('patient', fn ($pq) => $this->applyPatientSearch($pq, $search));
            });
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (Discharge $d) => $this->payload($d)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /** CP / MO request discharge — Admin confirms later. */
    public function requestDischarge(Request $request): JsonResponse
    {
        $request->user()?->loadMissing('role');
        $slug = (string) ($request->user()?->role?->slug ?? '');
        if (! in_array($slug, ['consultant-psychiatrist', 'medical-officer', 'doctor'], true)) {
            return response()->json([
                'message' => 'Only Consultant Psychiatrist or Medical Officer can request discharge.',
            ], 403);
        }

        $data = $request->validate([
            'admission_id' => ['required', 'exists:admissions,id'],
            'final_summary' => ['nullable', 'string'],
        ]);

        $admission = Admission::query()->with('patient')->findOrFail($data['admission_id']);

        if ($admission->status !== 'active') {
            return response()->json(['message' => 'Only active admissions can request discharge.'], 422);
        }

        if ($admission->patient?->status === 'discharge_requested') {
            return response()->json(['message' => 'Discharge already requested for this patient.'], 422);
        }

        $condition = $this->latestConditionForPatient((int) $admission->patient_id);
        if ($condition !== 'normal') {
            return response()->json([
                'message' => 'Only Normal condition patients can request discharge.',
                'code' => 'condition_blocked',
            ], 422);
        }

        // Discharge request reaches Admin only when plan + canteen dues are fully cleared.
        if ($block = AdmissionFeeClearance::assertCleared($admission)) {
            return response()->json([
                'message' => $block,
                'code' => 'fee_not_cleared',
            ], 422);
        }

        $admission->patient?->update([
            'status' => 'discharge_requested',
            'updated_by' => $request->user()->id,
        ]);

        if (! empty($data['final_summary'])) {
            $admission->update([
                'clinical_notes' => trim(($admission->clinical_notes ? $admission->clinical_notes."\n" : '').'Discharge request: '.$data['final_summary']),
                'updated_by' => $request->user()->id,
            ]);
        }

        Audit::log('discharge.request', 'discharge', 'admission', $admission->id, "Discharge requested for {$admission->admission_code}");

        app(AppNotifier::class)->notifyRoleSlugs(
            ['admin'],
            'discharge.requested',
            'Discharge request',
            ($admission->patient?->full_name ?: 'Patient').' · '.$admission->patient?->patient_code.' · fees cleared',
            '/app/patients/'.$admission->patient_id,
            [
                'patient_id' => $admission->patient_id,
                'admission_id' => $admission->id,
                'management_status' => 'discharge_requested',
            ],
            $request->user()->id,
        );

        return response()->json([
            'message' => 'Discharge requested. Waiting for admin confirmation.',
            'data' => [
                'admission_id' => $admission->id,
                'patient_status' => 'discharge_requested',
            ],
        ]);
    }

    /** CP / MO asks Finance to clear plan dues before discharge (notification only). */
    public function notifyFinance(Request $request): JsonResponse
    {
        $request->user()?->loadMissing('role');
        $slug = (string) ($request->user()?->role?->slug ?? '');
        if (! in_array($slug, ['consultant-psychiatrist', 'medical-officer', 'doctor'], true)) {
            return response()->json([
                'message' => 'Only Consultant Psychiatrist or Medical Officer can send this notice.',
            ], 403);
        }

        $data = $request->validate([
            'admission_id' => ['required', 'exists:admissions,id'],
        ]);

        $admission = Admission::query()->with('patient')->findOrFail($data['admission_id']);

        if ($admission->status !== 'active') {
            return response()->json(['message' => 'Only active admissions can be notified.'], 422);
        }

        $fee = AdmissionFeeClearance::forAdmission($admission);
        if ($fee['plan_cleared']) {
            return response()->json([
                'message' => 'Plan fees are already cleared.',
            ], 422);
        }

        $name = $admission->patient?->full_name ?: 'Patient';
        $code = $admission->patient?->patient_code ?: '';
        $balance = number_format((float) $fee['balance'], 0);

        app(AppNotifier::class)->notifyRoleSlugs(
            ['finance'],
            'discharge.fee_clearance',
            'Clear plan fee for discharge',
            "Please clear plan fee for {$name}".($code ? " · {$code}" : '')." (balance PKR {$balance}). Needed for discharge.",
            '/app/fee-clearance/'.$admission->id,
            [
                'patient_id' => $admission->patient_id,
                'admission_id' => $admission->id,
                'balance' => $fee['balance'],
                'clearance_type' => 'plan',
            ],
            $request->user()->id,
        );

        Audit::log(
            'discharge.notify_finance',
            'discharge',
            'admission',
            $admission->id,
            "Asked Finance to clear plan fees for {$admission->admission_code}"
        );

        return response()->json([
            'message' => 'Finance notified to clear plan fee.',
        ]);
    }

    /** CP / MO asks Canteen to clear unpaid khata before discharge. */
    public function notifyCanteen(Request $request): JsonResponse
    {
        $request->user()?->loadMissing('role');
        $slug = (string) ($request->user()?->role?->slug ?? '');
        if (! in_array($slug, ['consultant-psychiatrist', 'medical-officer', 'doctor'], true)) {
            return response()->json([
                'message' => 'Only Consultant Psychiatrist or Medical Officer can send this notice.',
            ], 403);
        }

        $data = $request->validate([
            'admission_id' => ['required', 'exists:admissions,id'],
        ]);

        $admission = Admission::query()->with('patient')->findOrFail($data['admission_id']);

        if ($admission->status !== 'active') {
            return response()->json(['message' => 'Only active admissions can be notified.'], 422);
        }

        $fee = AdmissionFeeClearance::forAdmission($admission);
        if ($fee['canteen_cleared']) {
            return response()->json([
                'message' => 'Canteen dues are already cleared.',
            ], 422);
        }

        $name = $admission->patient?->full_name ?: 'Patient';
        $code = $admission->patient?->patient_code ?: '';
        $balance = number_format((float) $fee['canteen_balance'], 0);

        app(AppNotifier::class)->notifyRoleSlugs(
            ['canteen'],
            'discharge.canteen_clearance',
            'Clear canteen dues for discharge',
            "Please clear canteen dues for {$name}".($code ? " · {$code}" : '')." (due PKR {$balance}). Needed for discharge.",
            '/app/canteen?tab=khata&patient_id='.$admission->patient_id,
            [
                'patient_id' => $admission->patient_id,
                'admission_id' => $admission->id,
                'canteen_balance' => $fee['canteen_balance'],
                'clearance_type' => 'canteen',
            ],
            $request->user()->id,
        );

        Audit::log(
            'discharge.notify_canteen',
            'discharge',
            'admission',
            $admission->id,
            "Asked Canteen to clear dues for {$admission->admission_code}"
        );

        return response()->json([
            'message' => 'Canteen notified to clear this patient dues.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'admission_id' => ['required', 'exists:admissions,id'],
            'discharged_at' => ['nullable', 'date'],
            'final_summary' => ['nullable', 'string'],
            'aftercare_instructions' => ['nullable', 'string'],
            'follow_up_date' => ['nullable', 'date'],
            'belongings_handover' => ['nullable', 'string'],
            'family_handover' => ['nullable', 'string'],
            'fee_clearance_notes' => ['nullable', 'string'],
        ]);

        $admission = Admission::query()->with(['patient', 'bed'])->findOrFail($data['admission_id']);

        if ($admission->status !== 'active') {
            return response()->json(['message' => 'Only active admissions can be discharged.'], 422);
        }

        if (Discharge::query()->where('admission_id', $admission->id)->exists()) {
            return response()->json(['message' => 'This admission is already discharged.'], 422);
        }

        if ($block = AdmissionFeeClearance::assertCleared($admission)) {
            return response()->json(['message' => $block], 422);
        }

        $fee = AdmissionFeeClearance::forAdmission($admission);
        if (empty($data['fee_clearance_notes'])) {
            $data['fee_clearance_notes'] = sprintf(
                'Plan total %s · Paid %s · Plan balance %s · Canteen due %s',
                number_format($fee['total_fee'], 0),
                number_format($fee['paid_amount'], 0),
                number_format($fee['balance'], 0),
                number_format($fee['canteen_balance'], 0)
            );
        }

        $discharge = DB::transaction(function () use ($request, $data, $admission) {
            $discharge = Discharge::query()->create([
                'discharge_code' => $this->nextCode(),
                'admission_id' => $admission->id,
                'patient_id' => $admission->patient_id,
                'discharged_at' => $data['discharged_at'] ?? now(),
                'final_summary' => $data['final_summary'] ?? null,
                'aftercare_instructions' => $data['aftercare_instructions'] ?? null,
                'follow_up_date' => $data['follow_up_date'] ?? null,
                'belongings_handover' => $data['belongings_handover'] ?? null,
                'family_handover' => $data['family_handover'] ?? null,
                'fee_clearance_notes' => $data['fee_clearance_notes'] ?? null,
                'status' => 'completed',
                'created_by' => $request->user()->id,
            ]);

            $admission->update([
                'status' => 'discharged',
                'updated_by' => $request->user()->id,
            ]);

            if ($admission->bed) {
                $admission->bed->update(['status' => 'cleaning']);
            }

            $admission->patient?->update([
                'status' => 'discharged',
                'updated_by' => $request->user()->id,
            ]);

            TreatmentPlan::query()
                ->where('admission_id', $admission->id)
                ->whereIn('status', ['draft', 'active'])
                ->update([
                    'status' => 'completed',
                    'updated_by' => $request->user()->id,
                ]);

            return $discharge->load(['patient', 'admission.bed.room']);
        });

        Audit::log('discharge.create', 'discharge', 'discharge', $discharge->id, "Discharge {$discharge->discharge_code}");

        return response()->json([
            'message' => 'Patient discharged successfully',
            'data' => $this->payload($discharge),
        ], 201);
    }

    public function show(Discharge $discharge): JsonResponse
    {
        $discharge->load(['patient', 'admission.bed.room']);

        return response()->json(['data' => $this->payload($discharge)]);
    }

    private function latestConditionForPatient(int $patientId): string
    {
        if ($patientId < 1) {
            return 'normal';
        }

        $note = NursingNote::query()
            ->where('patient_id', $patientId)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->first();

        return $this->conditionFromNote($note);
    }

    /** Live vitals assess — matches Doctor Vitals board badges/filters. */
    private function conditionFromNote(?NursingNote $note): string
    {
        if (! $note) {
            return 'normal';
        }

        return VitalCondition::resolveLevel([
            'temperature' => $note->temperature,
            'pulse' => $note->pulse,
            'respiratory_rate' => $note->respiratory_rate,
            'spo2' => $note->spo2,
            'bp_systolic' => $note->bp_systolic,
            'bp_diastolic' => $note->bp_diastolic,
            'blood_sugar_mg_dl' => $note->blood_sugar_mg_dl,
            'pain_score' => $note->pain_score,
        ], $note->condition);
    }

    private function conditionLabel(string $level): string
    {
        return match ($level) {
            'emergency' => 'Emergency',
            'serious' => 'Critical',
            'watch' => 'Watch',
            'pending' => 'Request pending',
            'discharged' => 'Discharged',
            default => 'Normal',
        };
    }

    /**
     * Case-insensitive name/code search.
     * Tokens match name-part prefixes (so "Ali" ≠ "Malik"); multi-word = all tokens.
     */
    private function applyPatientSearch($patientQuery, string $search): void
    {
        $term = preg_replace('/\s+/u', ' ', trim($search)) ?? '';
        if ($term === '') {
            return;
        }

        $tokens = preg_split('/\s+/u', mb_strtolower($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $patientQuery->where(function ($q) use ($term, $tokens) {
            $q->where('patient_code', 'like', '%'.$term.'%');

            if ($tokens === []) {
                return;
            }

            // Every token must prefix first_name or last_name (case-insensitive).
            // Avoids substring false hits like "Ali" ⊂ "Malik".
            $q->orWhere(function ($nameQ) use ($tokens) {
                foreach ($tokens as $token) {
                    $like = $token.'%';
                    $nameQ->where(function ($part) use ($like) {
                        $part->whereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', [$like]);
                    });
                }
            });
        });
    }

    private function candidatePayload(Admission $admission): array
    {
        $fee = AdmissionFeeClearance::forAdmission($admission);
        $joined = $admission->admitted_at;

        return [
            'admission_id' => $admission->id,
            'admission_code' => $admission->admission_code,
            'admitted_at' => $joined?->toDateTimeString(),
            'admitted_at_label' => $joined?->format('d M Y'),
            'program_days' => $admission->program_days,
            'package_name' => $admission->package_name,
            'bed_code' => $admission->bed?->bed_code,
            'room_name' => $admission->bed?->room?->name,
            'patient' => [
                'id' => $admission->patient?->id,
                'patient_code' => $admission->patient?->patient_code,
                'full_name' => $admission->patient?->full_name,
                'phone' => $admission->patient?->phone,
                'status' => $admission->patient?->status,
                'plan_days' => $admission->patient?->plan_days,
            ],
            'fee' => $fee,
        ];
    }

    private function payload(Discharge $discharge): array
    {
        return [
            'id' => $discharge->id,
            'discharge_code' => $discharge->discharge_code,
            'status' => $discharge->status,
            'discharged_at' => $discharge->discharged_at?->toDateTimeString(),
            'final_summary' => $discharge->final_summary,
            'aftercare_instructions' => $discharge->aftercare_instructions,
            'follow_up_date' => $discharge->follow_up_date?->format('Y-m-d'),
            'belongings_handover' => $discharge->belongings_handover,
            'family_handover' => $discharge->family_handover,
            'fee_clearance_notes' => $discharge->fee_clearance_notes,
            'patient' => [
                'id' => $discharge->patient?->id,
                'patient_code' => $discharge->patient?->patient_code,
                'full_name' => $discharge->patient?->full_name,
                'status' => $discharge->patient?->status,
            ],
            'admission' => [
                'id' => $discharge->admission?->id,
                'admission_code' => $discharge->admission?->admission_code,
                'bed_code' => $discharge->admission?->bed?->bed_code,
                'room_name' => $discharge->admission?->bed?->room?->name,
                'admitted_at' => $discharge->admission?->admitted_at?->toDateTimeString(),
            ],
        ];
    }

    private function nextCode(): string
    {
        $year = now()->format('Y');
        $prefix = "DIS-{$year}-";
        $latest = Discharge::query()
            ->where('discharge_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('discharge_code');

        $next = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
