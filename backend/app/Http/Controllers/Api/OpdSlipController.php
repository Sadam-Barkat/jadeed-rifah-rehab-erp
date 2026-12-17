<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\OpdSlip;
use App\Models\User;
use App\Services\AppNotifier;
use App\Support\Audit;
use App\Support\PkPhone;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OpdSlipController extends Controller
{
    private const DOCTOR_SLUGS = [
        'consultant-psychiatrist',
        'medical-officer',
        'doctor',
    ];

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 30), 1), 100);

        $query = OpdSlip::query()
            ->with([
                'doctor:id,name',
                'creator:id,name',
                'completer:id,name',
                'invoice:id,invoice_code,package_name,amount,discount,total_amount,paid_amount,balance,status,due_date,installment_no,guest_name,guest_phone,notes,opd_slip_id',
            ])
            ->orderByDesc('created_at_slip')
            ->orderByDesc('id');

        $yearRaw = strtolower(trim((string) $request->get('year', '')));
        $monthRaw = strtolower(trim((string) $request->get('month', '')));
        $dateRaw = trim((string) $request->get('date', ''));

        if ($dateRaw !== '') {
            try {
                $day = Carbon::parse($dateRaw)->toDateString();
                $query->whereDate('created_at_slip', $day);
            } catch (\Throwable) {
                // ignore
            }
        } else {
            if ($yearRaw !== '' && $yearRaw !== 'all') {
                $year = (int) $yearRaw;
                if ($year >= 2020 && $year <= 2100) {
                    $query->whereYear('created_at_slip', $year);
                }
            }
            if ($monthRaw !== '' && $monthRaw !== 'all' && $monthRaw !== 'none') {
                $month = (int) $monthRaw;
                if ($month >= 1 && $month <= 12) {
                    $query->whereMonth('created_at_slip', $month);
                }
            }
        }

        $slug = $request->user()?->loadMissing('role')->role?->slug ?? '';
        $financeStatuses = ['fee_set', 'invoiced', 'paid'];
        $status = trim((string) $request->get('status', ''));

        if ($slug === 'finance') {
            // Finance only after doctor sets fee — not on admin assign.
            if ($status !== '' && $status !== 'all' && in_array($status, $financeStatuses, true)) {
                $query->where('status', $status);
            } else {
                $query->whereIn('status', $financeStatuses);
            }
        } elseif ($status !== '' && $status !== 'all' && in_array($status, OpdSlip::STATUSES, true)) {
            $query->where('status', $status);
        } else {
            $query->where('status', '!=', 'void');
        }

        if ($request->boolean('mine') || in_array($slug, self::DOCTOR_SLUGS, true)) {
            $query->where('doctor_user_id', $request->user()->id);
        }

        if ($search = trim((string) $request->get('search', ''))) {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like) {
                $q->where('slip_code', 'like', $like)
                    ->orWhere('patient_name', 'like', $like)
                    ->orWhere('father_name', 'like', $like)
                    ->orWhere('cnic', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('doctor_name', 'like', $like);
            });
        }

        $paginator = $query->paginate($perPage);

        $years = OpdSlip::query()
            ->whereNotNull('created_at_slip')
            ->selectRaw('DISTINCT YEAR(created_at_slip) as y')
            ->orderBy('y')
            ->pluck('y')
            ->map(fn ($y) => (int) $y)
            ->filter()
            ->values()
            ->all();
        if (! in_array((int) now()->year, $years, true)) {
            $years[] = (int) now()->year;
            sort($years);
        }

        return response()->json([
            'data' => collect($paginator->items())->map(fn (OpdSlip $s) => $this->payload($s))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'available_years' => $years,
            ],
        ]);
    }

    public function doctors(): JsonResponse
    {
        $rows = User::query()
            ->with('role:id,name,slug')
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereIn('slug', self::DOCTOR_SLUGS))
            ->orderBy('name')
            ->get(['id', 'name', 'staff_code', 'role_id']);

        return response()->json([
            'data' => $rows->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'staff_code' => $u->staff_code,
                'role_name' => $u->role?->name,
            ])->values()->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'patient_name' => ['required', 'string', 'max:120'],
            'father_name' => ['nullable', 'string', 'max:120'],
            'cnic' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $name = trim((string) $data['patient_name']);
        if ($name === '') {
            return response()->json(['message' => 'Patient name is required.'], 422);
        }

        $cnic = $this->normalizeCnic($data['cnic'] ?? null);
        $phone = $this->normalizePhone($data['phone'] ?? null);

        $slip = DB::transaction(function () use ($request, $data, $name, $cnic, $phone) {
            $year = (int) now()->year;
            $code = $this->nextCode($year);

            return OpdSlip::query()->create([
                'slip_code' => $code,
                'patient_name' => $name,
                'father_name' => trim((string) ($data['father_name'] ?? '')) ?: null,
                'cnic' => $cnic,
                'phone' => $phone,
                'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
                'status' => 'pending',
                'created_by' => $request->user()->id,
                'created_at_slip' => now(),
                'printed_at' => now(),
            ]);
        });

        $slip->load(['doctor', 'creator', 'completer']);

        Audit::log('opd_slip.create', 'opd', 'opd_slip', $slip->id, "OPD slip {$slip->slip_code}");

        app(AppNotifier::class)->notifyRoleSlugs(
            ['admin'],
            'opd_slip.pending',
            'New OPD slip',
            "{$slip->slip_code} · {$slip->patient_name}",
            '/app/admin/opd-slip?slip_id='.$slip->id,
            [
                'opd_slip_id' => $slip->id,
                'slip_code' => $slip->slip_code,
            ],
            $request->user()->id
        );

        return response()->json([
            'message' => 'OPD slip created',
            'data' => $this->payload($slip),
        ], 201);
    }

    public function show(OpdSlip $opdSlip): JsonResponse
    {
        $opdSlip->load(['doctor', 'creator', 'completer', 'invoice']);

        return response()->json(['data' => $this->payload($opdSlip)]);
    }

    /** Admin: assign doctor (notify doctor). */
    public function done(Request $request, OpdSlip $opdSlip): JsonResponse
    {
        if (($request->user()?->role?->slug ?? '') !== 'admin') {
            return response()->json(['message' => 'Only admin can assign OPD slips.'], 403);
        }

        if (in_array($opdSlip->status, ['assigned', 'fee_set', 'invoiced', 'paid'], true)) {
            return response()->json([
                'message' => 'Already assigned.',
                'data' => $this->payload($opdSlip->load(['doctor', 'creator', 'completer'])),
            ]);
        }
        if ($opdSlip->status !== 'pending') {
            return response()->json(['message' => 'Only pending OPD slips can be assigned.'], 422);
        }

        $data = $request->validate([
            'doctor_user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $doctor = User::query()
            ->with('role:id,name,slug')
            ->where('id', $data['doctor_user_id'])
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereIn('slug', self::DOCTOR_SLUGS))
            ->first();

        if (! $doctor) {
            return response()->json(['message' => 'Select an active doctor.'], 422);
        }

        $opdSlip->update([
            'status' => 'assigned',
            'doctor_user_id' => $doctor->id,
            'doctor_name' => $doctor->name,
            'done_by' => $request->user()->id,
            'done_at' => now(),
        ]);

        $opdSlip->load(['doctor', 'creator', 'completer']);

        Audit::log('opd_slip.assign', 'opd', 'opd_slip', $opdSlip->id, "Assigned {$opdSlip->slip_code} → {$doctor->name}");

        app(AppNotifier::class)->notifyUsers(
            [$doctor->id],
            'opd_slip.assigned',
            'New OPD slip',
            "{$opdSlip->slip_code} · {$opdSlip->patient_name}",
            '/app/doctors?tab=opd-slip&slip_id='.$opdSlip->id,
            [
                'opd_slip_id' => $opdSlip->id,
                'slip_code' => $opdSlip->slip_code,
            ],
            $request->user()->id
        );

        return response()->json([
            'message' => 'Doctor assigned',
            'data' => $this->payload($opdSlip),
        ]);
    }

    /** Doctor: set consultation fee → finance. */
    public function doctorDone(Request $request, OpdSlip $opdSlip): JsonResponse
    {
        $user = $request->user();
        $slug = $user?->role?->slug ?? '';
        if (! in_array($slug, self::DOCTOR_SLUGS, true)) {
            return response()->json(['message' => 'Only doctor can set OPD fee.'], 403);
        }
        if ((int) $opdSlip->doctor_user_id !== (int) $user->id) {
            return response()->json(['message' => 'This OPD slip is not assigned to you.'], 403);
        }
        if ($opdSlip->status !== 'assigned') {
            return response()->json(['message' => 'Only assigned OPD slips can be completed.'], 422);
        }

        $data = $request->validate([
            'fee_amount' => ['required', 'numeric', 'min:1', 'max:9999999'],
        ]);

        $fee = round((float) $data['fee_amount'], 2);
        $doctorShare = round($fee * 0.5, 2);
        $hospitalShare = round($fee - $doctorShare, 2);

        $opdSlip->update([
            'status' => 'fee_set',
            'fee_amount' => $fee,
            'doctor_share' => $doctorShare,
            'hospital_share' => $hospitalShare,
            'doctor_done_at' => now(),
        ]);

        $opdSlip->load(['doctor', 'creator', 'completer']);

        Audit::log('opd_slip.fee_set', 'opd', 'opd_slip', $opdSlip->id, "Fee {$fee} on {$opdSlip->slip_code}");

        app(AppNotifier::class)->notifyRoleSlugs(
            ['finance'],
            'opd_slip.fee_set',
            'OPD fee ready',
            "{$opdSlip->slip_code} · {$opdSlip->patient_name} · PKR ".number_format($fee, 0),
            '/app/billing?tab=opd&slip_id='.$opdSlip->id,
            [
                'opd_slip_id' => $opdSlip->id,
                'slip_code' => $opdSlip->slip_code,
                'fee_amount' => $fee,
            ],
            $user->id
        );

        return response()->json([
            'message' => 'Fee set — sent to finance',
            'data' => $this->payload($opdSlip),
        ]);
    }

    /** Finance: create single OPD invoice (no installments). */
    public function createInvoice(Request $request, OpdSlip $opdSlip): JsonResponse
    {
        $slug = $request->user()?->role?->slug ?? '';
        if (! in_array($slug, ['finance', 'admin'], true)) {
            return response()->json(['message' => 'Only finance can create OPD invoices.'], 403);
        }
        if ($opdSlip->status !== 'fee_set') {
            return response()->json(['message' => 'OPD slip is not ready for invoice.'], 422);
        }
        if ($opdSlip->invoice_id) {
            return response()->json(['message' => 'Invoice already exists.'], 422);
        }

        $fee = round((float) $opdSlip->fee_amount, 2);
        if ($fee <= 0) {
            return response()->json(['message' => 'Fee amount is missing.'], 422);
        }

        $invoice = DB::transaction(function () use ($request, $opdSlip, $fee) {
            $code = $this->nextInvoiceCode();
            $invoice = Invoice::query()->create([
                'invoice_code' => $code,
                'admission_id' => null,
                'patient_id' => null,
                'opd_slip_id' => $opdSlip->id,
                'package_name' => 'OPD consultation',
                'program_days' => 1,
                'amount' => $fee,
                'discount' => 0,
                'total_amount' => $fee,
                'installment_count' => 1,
                'installment_no' => 1,
                'paid_amount' => 0,
                'balance' => $fee,
                'status' => 'unpaid',
                'issued_at' => now(),
                'due_date' => now()->toDateString(),
                'notes' => 'OPD · '.$opdSlip->slip_code.' · Dr '.$opdSlip->doctor_name,
                'guest_name' => $opdSlip->patient_name,
                'guest_phone' => $opdSlip->phone,
                'created_by' => $request->user()->id,
            ]);

            $opdSlip->update([
                'status' => 'invoiced',
                'invoice_id' => $invoice->id,
                'invoiced_at' => now(),
            ]);

            return $invoice;
        });

        Audit::log('opd_slip.invoice', 'opd', 'invoice', $invoice->id, "OPD invoice {$invoice->invoice_code}");

        return response()->json([
            'message' => 'OPD invoice created',
            'data' => [
                'opd_slip' => $this->payload($opdSlip->fresh()->load(['doctor', 'creator', 'completer', 'invoice'])),
                'invoice' => [
                    'id' => $invoice->id,
                    'invoice_code' => $invoice->invoice_code,
                    'total_amount' => (float) $invoice->total_amount,
                    'balance' => (float) $invoice->balance,
                    'status' => $invoice->status,
                    'guest_name' => $invoice->guest_name,
                    'opd_slip_id' => $invoice->opd_slip_id,
                ],
            ],
        ], 201);
    }

    private function payload(OpdSlip $slip): array
    {
        return [
            'id' => $slip->id,
            'slip_code' => $slip->slip_code,
            'patient_name' => $slip->patient_name,
            'father_name' => $slip->father_name,
            'cnic' => $slip->cnic,
            'phone' => $slip->phone,
            'notes' => $slip->notes,
            'status' => $slip->status,
            'doctor_user_id' => $slip->doctor_user_id,
            'doctor_name' => $slip->doctor_name ?: $slip->doctor?->name,
            'fee_amount' => $slip->fee_amount !== null ? (float) $slip->fee_amount : null,
            'doctor_share' => $slip->doctor_share !== null ? (float) $slip->doctor_share : null,
            'hospital_share' => $slip->hospital_share !== null ? (float) $slip->hospital_share : null,
            'invoice_id' => $slip->invoice_id,
            'payment_id' => $slip->payment_id,
            'invoice' => $slip->invoice_id && $slip->invoice ? [
                'id' => $slip->invoice->id,
                'invoice_code' => $slip->invoice->invoice_code,
                'package_name' => $slip->invoice->package_name,
                'total_amount' => (float) $slip->invoice->total_amount,
                'paid_amount' => (float) $slip->invoice->paid_amount,
                'balance' => (float) $slip->invoice->balance,
                'status' => $slip->invoice->status,
                'due_date' => $slip->invoice->due_date
                    ? (is_string($slip->invoice->due_date)
                        ? $slip->invoice->due_date
                        : $slip->invoice->due_date->format('Y-m-d'))
                    : null,
                'installment_no' => (int) ($slip->invoice->installment_no ?: 1),
                'guest_name' => $slip->invoice->guest_name,
                'guest_phone' => $slip->invoice->guest_phone,
                'notes' => $slip->invoice->notes,
            ] : null,
            'created_at' => $slip->created_at_slip?->toDateTimeString(),
            'created_at_label' => $slip->created_at_slip?->format('d M Y, h:i a'),
            'done_at' => $slip->done_at?->toDateTimeString(),
            'done_at_label' => $slip->done_at?->format('d M Y, h:i a'),
            'doctor_done_at_label' => $slip->doctor_done_at?->format('d M Y, h:i a'),
            'created_by_name' => $slip->creator?->name,
            'done_by_name' => $slip->completer?->name,
            'org' => 'Jadeed Rifah Rehab & Care Center',
        ];
    }

    private function nextInvoiceCode(): string
    {
        $prefix = 'INV-'.now()->format('Ym').'-';
        $latest = Invoice::query()
            ->where('invoice_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('invoice_code');
        $next = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function nextCode(int $year): string
    {
        $prefix = sprintf('OPD-%04d-', $year);
        $latest = OpdSlip::query()
            ->where('slip_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('slip_code');
        $next = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function normalizeCnic(?string $cnic): ?string
    {
        if ($cnic === null || trim($cnic) === '') {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $cnic) ?: '';
        if (strlen($digits) !== 13) {
            throw ValidationException::withMessages([
                'cnic' => ['CNIC must be 13 digits (XXXXX-XXXXXXX-X).'],
            ]);
        }

        return substr($digits, 0, 5).'-'.substr($digits, 5, 7).'-'.substr($digits, 12, 1);
    }

    private function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $normalized = PkPhone::normalize($phone);
        if ($normalized === false) {
            throw ValidationException::withMessages([
                'phone' => ['Phone must start with 03 or +92.'],
            ]);
        }

        return $normalized;
    }
}
