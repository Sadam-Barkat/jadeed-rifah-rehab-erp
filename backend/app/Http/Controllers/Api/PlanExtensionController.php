<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admission;
use App\Models\FeePackage;
use App\Models\PlanExtension;
use App\Services\AppNotifier;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlanExtensionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 20), 1), 50);
        $query = PlanExtension::query()
            ->with(['patient', 'admission', 'feePackage', 'requester:id,name', 'reviewer:id,name'])
            ->latest('id');

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        if ($search = trim((string) $request->get('search', $request->get('q', '')))) {
            $query->where(function ($q) use ($search) {
                $q->where('extension_code', 'like', "%{$search}%")
                    ->orWhere('package_name', 'like', "%{$search}%")
                    ->orWhereHas('patient', function ($pq) use ($search) {
                        $pq->where('patient_code', 'like', "%{$search}%")
                            ->orWhere('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%");
                    });
            });
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (PlanExtension $row) => $this->payload($row)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'pending_count' => PlanExtension::query()->where('status', 'pending')->count(),
            ],
        ]);
    }

    /** Active admissions available for plan extension (blocked ones still listed with reason). */
    public function eligible(Request $request): JsonResponse
    {
        $search = trim((string) $request->get('search', $request->get('q', '')));

        // Active stays, plus anyone still in Payment pending (unpaid balance) even if discharged.
        $query = Admission::query()
            ->with([
                'patient',
                'planExtensions' => fn ($q) => $q->whereIn('status', ['pending', 'approved'])->latest('id'),
            ])
            ->where(function ($q) {
                $q->where('status', 'active')
                    ->orWhereHas('invoices', function ($iq) {
                        $iq->where('status', 'unpaid')->where('balance', '>', 0);
                    });
            })
            ->latest('admitted_at');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('admission_code', 'like', "%{$search}%")
                    ->orWhereHas('patient', function ($pq) use ($search) {
                        $pq->where('patient_code', 'like', "%{$search}%")
                            ->orWhere('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%");
                    });
            });
        }

        $rows = $query->limit(200)->get();

        return response()->json([
            'data' => $rows->map(function (Admission $a) {
                $openExt = $a->planExtensions->first();
                $blockReason = null;
                if ($openExt?->status === 'pending') {
                    $blockReason = 'Extension awaiting admin approval';
                } elseif ($openExt?->status === 'approved') {
                    $blockReason = 'Create extension fee first';
                }

                $labelExtra = $a->status !== 'active' ? ' · discharged' : '';

                return [
                    'id' => $a->id,
                    'admission_code' => $a->admission_code,
                    'status' => $a->status,
                    'program_days' => (int) ($a->program_days ?: $a->patient?->plan_days ?: 0),
                    'package_name' => $a->package_name,
                    'admitted_at' => $a->admitted_at?->toDateTimeString(),
                    'can_extend' => $blockReason === null,
                    'block_reason' => $blockReason,
                    'patient' => [
                        'id' => $a->patient?->id,
                        'patient_code' => $a->patient?->patient_code,
                        'full_name' => $a->patient?->full_name,
                        'plan_days' => $a->patient?->plan_days,
                    ],
                    'label_extra' => $labelExtra,
                ];
            })->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'admission_id' => ['required', 'exists:admissions,id'],
            'fee_package_id' => ['required', 'exists:fee_packages,id'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $admission = Admission::query()->with('patient')->findOrFail($data['admission_id']);
        $hasDue = $admission->invoices()
            ->where('status', 'unpaid')
            ->where('balance', '>', 0)
            ->exists();
        if ($admission->status !== 'active' && ! $hasDue) {
            return response()->json(['message' => 'Only active admissions (or unpaid pending fees) can be extended.'], 422);
        }

        $openExt = PlanExtension::query()
            ->where('admission_id', $admission->id)
            ->whereIn('status', ['pending', 'approved'])
            ->latest('id')
            ->first();
        if ($openExt?->status === 'pending') {
            return response()->json(['message' => 'An extension request is already awaiting admin approval.'], 422);
        }
        if ($openExt?->status === 'approved') {
            return response()->json(['message' => 'Create the extension fee first (Create Invoice), then request another extension.'], 422);
        }

        $package = FeePackage::query()->findOrFail($data['fee_package_id']);
        if ($package->status !== 'active') {
            return response()->json(['message' => 'Selected fee plan is inactive.'], 422);
        }

        $fromDays = (int) ($admission->program_days ?: $admission->patient?->plan_days ?: 0);
        $addDays = (int) $package->program_days;
        if ($addDays < 1) {
            return response()->json(['message' => 'Invalid extension plan days.'], 422);
        }

        $row = PlanExtension::query()->create([
            'extension_code' => $this->nextCode(),
            'admission_id' => $admission->id,
            'patient_id' => $admission->patient_id,
            'fee_package_id' => $package->id,
            'from_program_days' => $fromDays,
            'add_program_days' => $addDays,
            'to_program_days' => $fromDays + $addDays,
            'package_name' => $package->name,
            'amount' => (float) $package->amount,
            'status' => 'pending',
            'notes' => $data['notes'] ?? null,
            'requested_by' => $request->user()->id,
        ])->load(['patient', 'admission', 'feePackage', 'requester:id,name']);

        Audit::log(
            'plan_extension.request',
            'billing',
            'plan_extension',
            $row->id,
            "Extension {$row->extension_code}"
        );

        app(AppNotifier::class)->notifyRoleSlugs(
            ['admin'],
            'plan_extension.pending',
            'Plan extension request',
            ($row->patient?->full_name ?: 'Patient').' · +'.$addDays.' days · PKR '.number_format((float) $row->amount, 0),
            '/app/admin/fee-plans?tab=extensions',
            [
                'plan_extension_id' => $row->id,
                'patient_id' => $row->patient_id,
                'admission_id' => $row->admission_id,
            ],
            $request->user()->id,
        );

        return response()->json([
            'message' => 'Extension request sent for admin approval',
            'data' => $this->payload($row),
        ], 201);
    }

    public function show(PlanExtension $planExtension): JsonResponse
    {
        $planExtension->load(['patient', 'admission', 'feePackage', 'requester:id,name', 'reviewer:id,name']);

        return response()->json(['data' => $this->payload($planExtension)]);
    }

    public function approve(Request $request, PlanExtension $planExtension): JsonResponse
    {
        if ($planExtension->status !== 'pending') {
            return response()->json(['message' => 'Only pending extensions can be approved.'], 422);
        }

        try {
            $planExtension = DB::transaction(function () use ($request, $planExtension) {
                $row = PlanExtension::query()->lockForUpdate()->findOrFail($planExtension->id);
                if ($row->status !== 'pending') {
                    throw new \RuntimeException('Extension is no longer pending.');
                }

                $admission = Admission::query()->lockForUpdate()->findOrFail($row->admission_id);
                $hasDue = $admission->invoices()
                    ->where('status', 'unpaid')
                    ->where('balance', '>', 0)
                    ->exists();
                if ($admission->status !== 'active' && ! $hasDue) {
                    throw new \RuntimeException('Admission is not active.');
                }

                $toDays = (int) $row->to_program_days;
                $admission->update([
                    'status' => 'active',
                    'program_days' => $toDays,
                    'package_name' => $toDays.'-Day Program',
                ]);

                if ($admission->patient) {
                    $admission->patient->update([
                        'plan_days' => $toDays,
                        'status' => 'admitted',
                    ]);
                }

                $row->update([
                    'status' => 'approved',
                    'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(),
                    'rejection_reason' => null,
                ]);

                return $row->load(['patient', 'admission', 'feePackage', 'requester:id,name', 'reviewer:id,name']);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        Audit::log(
            'plan_extension.approve',
            'billing',
            'plan_extension',
            $planExtension->id,
            "Approved {$planExtension->extension_code}"
        );

        // One notice to Finance only (requester is usually Finance — avoid duplicate).
        app(AppNotifier::class)->notifyRoleSlugs(
            ['finance'],
            'plan_extension.approved',
            'Plan extended — create fee',
            ($planExtension->patient?->full_name ?: 'Patient')
                .' · +'.$planExtension->add_program_days.' days · now '.$planExtension->to_program_days
                .' days · PKR '.number_format((float) $planExtension->amount, 0),
            '/app/billing?tab=fees&fees=create&patient_id='.$planExtension->patient_id,
            [
                'plan_extension_id' => $planExtension->id,
                'patient_id' => $planExtension->patient_id,
                'admission_id' => $planExtension->admission_id,
            ],
            $request->user()->id,
        );

        return response()->json([
            'message' => 'Plan extended — finance can create the fee',
            'data' => $this->payload($planExtension),
        ]);
    }

    public function reject(Request $request, PlanExtension $planExtension): JsonResponse
    {
        if ($planExtension->status !== 'pending') {
            return response()->json(['message' => 'Only pending extensions can be rejected.'], 422);
        }

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $planExtension->update([
            'status' => 'rejected',
            'rejection_reason' => $data['reason'] ?? null,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        Audit::log(
            'plan_extension.reject',
            'billing',
            'plan_extension',
            $planExtension->id,
            "Rejected {$planExtension->extension_code}"
        );

        if ($planExtension->requested_by) {
            app(AppNotifier::class)->notifyUsers(
                [$planExtension->requested_by],
                'plan_extension.rejected',
                'Extension rejected',
                $data['reason'] ?: (($planExtension->patient?->full_name ?: 'Patient').' · request rejected'),
                '/app/billing?tab=fees&fees=extend',
                [
                    'plan_extension_id' => $planExtension->id,
                    'patient_id' => $planExtension->patient_id,
                ],
                $request->user()->id,
            );
        }

        return response()->json([
            'message' => 'Extension rejected',
            'data' => $this->payload(
                $planExtension->fresh()->load(['patient', 'admission', 'feePackage', 'requester:id,name', 'reviewer:id,name'])
            ),
        ]);
    }

    private function payload(PlanExtension $row): array
    {
        return [
            'id' => $row->id,
            'extension_code' => $row->extension_code,
            'from_program_days' => $row->from_program_days,
            'add_program_days' => $row->add_program_days,
            'to_program_days' => $row->to_program_days,
            'package_name' => $row->package_name,
            'amount' => (float) $row->amount,
            'fee_package_id' => $row->fee_package_id,
            'status' => $row->status,
            'notes' => $row->notes,
            'rejection_reason' => $row->rejection_reason,
            'requested_by_name' => $row->requester?->name,
            'reviewed_by_name' => $row->reviewer?->name,
            'reviewed_at' => $row->reviewed_at?->toDateTimeString(),
            'created_at' => optional($row->created_at)->toDateTimeString(),
            'patient' => [
                'id' => $row->patient?->id,
                'patient_code' => $row->patient?->patient_code,
                'full_name' => $row->patient?->full_name,
            ],
            'admission' => [
                'id' => $row->admission?->id,
                'admission_code' => $row->admission?->admission_code,
                'status' => $row->admission?->status,
                'program_days' => $row->admission?->program_days,
            ],
            'max_installments' => \App\Models\FeePlan::maxInstallments((int) $row->add_program_days),
        ];
    }

    private function nextCode(): string
    {
        $year = now()->format('Y');
        $prefix = "PX-{$year}-";
        $latest = PlanExtension::query()
            ->where('extension_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('extension_code');
        $next = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
