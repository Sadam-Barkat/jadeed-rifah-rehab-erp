<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admission;
use App\Models\CanteenSale;
use App\Models\Discharge;
use App\Models\DoctorRound;
use App\Models\FacilityBill;
use App\Models\InventoryMovement;
use App\Models\MaulanaSession;
use App\Models\MedicineDispense;
use App\Models\MedicineMovement;
use App\Models\MedicinePrescription;
use App\Models\NursingNote;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\PettyExpense;
use App\Models\PsychologySession;
use App\Models\StaffAttendance;
use App\Models\User;
use App\Models\VisitorLog;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
class MonthlyReportController extends Controller
{
    private const ROW_LIMIT = 80;

    /**
     * Calendar years/months for the report list.
     * Current year always includes Jan..current month so a month appears as soon as it starts;
     * download/print stay live against whatever data exists for that month.
     */
    public function meta(Request $request): JsonResponse
    {
        $user = $request->user()?->loadMissing('role');
        $slug = (string) ($user?->role?->slug ?? '');

        if ($slug === '' || in_array($slug, ['security-guard', 'cleaner'], true)) {
            return response()->json(['message' => 'Monthly report is not available for this role.'], 403);
        }

        $data = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $nowYear = (int) now()->year;
        $nowMonth = (int) now()->month;

        $years = collect($this->availableYearsForRole($user, $slug))
            ->push($nowYear)
            ->filter(fn ($y) => $y >= 2000 && $y <= 2100)
            ->map(fn ($y) => (int) $y)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        $year = (int) ($data['year'] ?? $nowYear);
        if (! in_array($year, $years, true)) {
            $year = $nowYear;
        }

        if ($year === $nowYear) {
            $months = range(1, $nowMonth);
        } elseif ($year < $nowYear) {
            $months = range(1, 12);
        } else {
            $months = [];
        }

        // Newest first for the UI list
        $months = array_values(array_reverse($months));

        return response()->json([
            'data' => [
                'years' => $years,
                'year' => $year,
                'months' => $months,
            ],
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user()?->loadMissing('role');
        $slug = (string) ($user?->role?->slug ?? '');

        if ($slug === '' || in_array($slug, ['security-guard', 'cleaner'], true)) {
            return response()->json(['message' => 'Monthly report is not available for this role.'], 403);
        }

        $data = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $year = (int) ($data['year'] ?? now()->year);
        $month = (int) ($data['month'] ?? now()->month);
        $from = Carbon::create($year, $month, 1)->startOfDay();
        $to = $from->copy()->endOfMonth()->endOfDay();

        $roleLabel = (string) ($user->role?->name ?: $slug);
        $periodLabel = $from->format('F Y');

        $payload = match ($slug) {
            'admin' => $this->adminReport($from, $to),
            'receptionist' => $this->receptionistReport($from, $to, $user),
            'gatekeeper' => $this->gatekeeperReport($from, $to, $user),
            'consultant-psychiatrist', 'doctor', 'medical-officer' => $this->doctorReport($from, $to, $slug, $user),
            'nurse' => $this->nurseReport($from, $to, $user),
            'finance' => $this->financeReport($from, $to, $user),
            'dispenser', 'pharmacist' => $this->dispenserReport($from, $to, $user),
            'inventory-manager' => $this->inventoryReport($from, $to, $user),
            'cook' => $this->cookReport($from, $to, $user),
            'canteen' => $this->canteenReport($from, $to, $user),
            'clinical-psychologist' => $this->psychologyReport($from, $to, $user),
            'maulana' => $this->maulanaReport($from, $to, $user),
            default => [
                'summary' => [],
                'sections' => [[
                    'title' => 'Overview',
                    'columns' => ['Note'],
                    'rows' => [['No monthly report template for this role.']],
                ]],
            ],
        };

        $summary = $payload['summary'] ?? [];
        $blocks = $payload['blocks'] ?? [];
        if ($blocks === [] && $summary !== []) {
            $blocks = [[
                'title' => strtoupper($roleLabel),
                'kpis' => array_slice($summary, 0, 3),
                'lines' => array_map(
                    fn ($row) => ['label' => $row['label'] ?? '', 'value' => ($row['value'] ?? '').''],
                    array_slice($summary, 3)
                ),
            ]];
        }

        return response()->json([
            'data' => [
                'role' => $slug,
                'role_label' => $roleLabel,
                'title' => 'Jadeed Rifah Monthly Report',
                'year' => $year,
                'month' => $month,
                'period_label' => $periodLabel,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'generated_at' => now()->toDateTimeString(),
                'generated_by' => $user->name,
                'summary' => $summary,
                'blocks' => $blocks,
                'sections' => $payload['sections'] ?? [],
            ],
        ]);
    }

    private function adminReport(Carbon $from, Carbon $to): array
    {
        $registered = Patient::query()->whereBetween('created_at', [$from, $to])->count();
        $approved = Patient::query()
            ->where('status', 'approved')
            ->whereBetween('updated_at', [$from, $to])
            ->count();
        $rejected = Patient::query()
            ->where('status', 'rejected')
            ->whereBetween('updated_at', [$from, $to])
            ->count();
        $admitted = Admission::query()->whereBetween('admitted_at', [$from, $to])->count();
        $activeNow = Admission::query()->where('status', 'active')->count();
        $dischargeReq = Patient::query()->where('status', 'discharge_requested')->count();
        $discharged = Discharge::query()->whereBetween('discharged_at', [$from, $to])->count();

        $payments = Payment::query()
            ->where('approval_status', 'approved')
            ->whereBetween('paid_at', [$from, $to]);
        $paidTotal = (float) (clone $payments)->sum('amount');
        $paidCount = (clone $payments)->count();
        $pendingPay = Payment::query()->where('approval_status', 'pending')->count();

        $petty = PettyExpense::query()
            ->where('status', 'posted')
            ->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()]);
        $pettyTotal = (float) (clone $petty)->sum('amount');
        $pettyCount = (clone $petty)->count();

        $bills = FacilityBill::query()
            ->whereBetween('bill_date', [$from->toDateString(), $to->toDateString()]);
        $billTotal = (float) (clone $bills)->sum('amount');
        $billCount = (clone $bills)->count();

        $visitors = VisitorLog::query()->whereBetween('check_in_at', [$from, $to])->count();
        $attendance = StaffAttendance::query()->whereBetween('check_in_at', [$from, $to])->count();

        $rounds = DoctorRound::query()->whereBetween('round_at', [$from, $to])->count();
        $rx = MedicinePrescription::query()->whereBetween('prescribed_at', [$from, $to])->count();
        $notes = NursingNote::query()->whereBetween('recorded_at', [$from, $to])->count();
        $dispenses = MedicineDispense::query()->whereBetween('dispensed_at', [$from, $to])->count();
        $medIn = MedicineMovement::query()->where('type', 'in')->whereBetween('moved_at', [$from, $to])->count();
        $invIn = InventoryMovement::query()->where('type', 'in')->whereBetween('moved_at', [$from, $to])->count();
        $invOut = InventoryMovement::query()->where('type', 'out')->whereBetween('moved_at', [$from, $to])->count();
        $psych = PsychologySession::query()->whereBetween('session_at', [$from, $to])->count();
        $maulana = MaulanaSession::query()->whereBetween('session_at', [$from, $to])->count();

        $netOps = $paidTotal - $pettyTotal - $billTotal;

        $admitRows = Admission::query()
            ->with('patient')
            ->whereBetween('admitted_at', [$from, $to])
            ->latest('admitted_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (Admission $a) => [
                $a->admitted_at?->format('d M Y') ?: '—',
                $a->patient?->patient_code ?: '—',
                $a->patient?->full_name ?: '—',
                $a->admission_code ?: '—',
            ])
            ->all();

        $dischargeRows = Discharge::query()
            ->with('patient')
            ->whereBetween('discharged_at', [$from, $to])
            ->latest('discharged_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (Discharge $d) => [
                $d->discharged_at?->format('d M Y') ?: '—',
                $d->patient?->patient_code ?: '—',
                $d->patient?->full_name ?: '—',
                $d->discharge_code ?: '—',
            ])
            ->all();

        $payRows = Payment::query()
            ->with('patient')
            ->where('approval_status', 'approved')
            ->whereBetween('paid_at', [$from, $to])
            ->latest('paid_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (Payment $p) => [
                $p->paid_at?->format('d M Y') ?: '—',
                $p->payment_code ?: '—',
                $p->patient?->patient_code ?: '—',
                $p->patient?->full_name ?: '—',
                $this->money($p->amount),
                $p->method ?: '—',
            ])
            ->all();

        $visitorRows = VisitorLog::query()
            ->with('patient')
            ->whereBetween('check_in_at', [$from, $to])
            ->latest('check_in_at')
            ->limit(40)
            ->get()
            ->map(fn (VisitorLog $v) => [
                $v->check_in_at?->format('d M Y H:i') ?: '—',
                $v->visitor_name ?: '—',
                $v->patient?->patient_code ?: '—',
                $v->patient?->full_name ?: '—',
            ])
            ->all();

        $noteCondition = NursingNote::query()
            ->whereBetween('recorded_at', [$from, $to])
            ->selectRaw('`condition` as condition_level, COUNT(*) as c')
            ->groupByRaw('`condition`')
            ->pluck('c', 'condition_level');

        return [
            'summary' => [
                ['label' => 'Admissions', 'value' => (string) $admitted],
                ['label' => 'Discharges', 'value' => (string) $discharged],
                ['label' => 'Payment total (PKR)', 'value' => $this->money($paidTotal)],
                ['label' => 'Active now', 'value' => (string) $activeNow],
            ],
            'blocks' => [
                [
                    'title' => 'OVERALL',
                    'kpis' => [
                        ['label' => 'ADMISSIONS', 'value' => (string) $admitted],
                        ['label' => 'DISCHARGES', 'value' => (string) $discharged],
                        ['label' => 'NET CASH (PKR)', 'value' => $this->money($netOps)],
                    ],
                    'lines' => [
                        ['label' => 'Approved payments', 'value' => $this->money($paidTotal).' PKR'],
                        ['label' => 'Petty expenses', 'value' => $this->money($pettyTotal).' PKR'],
                        ['label' => 'Facility bills', 'value' => $this->money($billTotal).' PKR'],
                        ['label' => 'Active admissions now', 'value' => (string) $activeNow],
                        ['label' => 'Discharge requests pending', 'value' => (string) $dischargeReq],
                    ],
                ],
                [
                    'title' => 'PATIENTS',
                    'kpis' => [
                        ['label' => 'REGISTRATIONS', 'value' => (string) $registered],
                        ['label' => 'ADMISSIONS', 'value' => (string) $admitted],
                        ['label' => 'DISCHARGES', 'value' => (string) $discharged],
                    ],
                    'lines' => [
                        ['label' => 'Approved (updated this month)', 'value' => (string) $approved],
                        ['label' => 'Rejected (updated this month)', 'value' => (string) $rejected],
                        ['label' => 'Discharge requested (now)', 'value' => (string) $dischargeReq],
                        ['label' => 'Currently admitted', 'value' => (string) $activeNow],
                    ],
                ],
                [
                    'title' => 'CLINICAL',
                    'kpis' => [
                        ['label' => 'ROUNDS', 'value' => (string) $rounds],
                        ['label' => 'PRESCRIPTIONS', 'value' => (string) $rx],
                        ['label' => 'VITALS NOTES', 'value' => (string) $notes],
                    ],
                    'lines' => [
                        ['label' => 'Normal notes', 'value' => (string) ($noteCondition['normal'] ?? 0)],
                        ['label' => 'Watch notes', 'value' => (string) ($noteCondition['watch'] ?? 0)],
                        ['label' => 'Critical / emergency notes', 'value' => (string) (
                            (int) ($noteCondition['serious'] ?? 0) + (int) ($noteCondition['emergency'] ?? 0)
                        )],
                        ['label' => 'Psychology sessions', 'value' => (string) $psych],
                        ['label' => 'Spiritual guidance sessions', 'value' => (string) $maulana],
                    ],
                ],
                [
                    'title' => 'PHARMACY',
                    'kpis' => [
                        ['label' => 'DISPENSES', 'value' => (string) $dispenses],
                        ['label' => 'PRESCRIPTIONS', 'value' => (string) $rx],
                        ['label' => 'STOCK RECEIPTS', 'value' => (string) $medIn],
                    ],
                    'lines' => [
                        ['label' => 'Medicine dispense lines', 'value' => (string) $dispenses],
                        ['label' => 'Medicine stock-in movements', 'value' => (string) $medIn],
                    ],
                ],
                [
                    'title' => 'FINANCE',
                    'kpis' => [
                        ['label' => 'PAYMENTS', 'value' => (string) $paidCount],
                        ['label' => 'INCOME PKR', 'value' => $this->money($paidTotal)],
                        ['label' => 'OUTGOING PKR', 'value' => $this->money($pettyTotal + $billTotal)],
                    ],
                    'lines' => [
                        ['label' => 'Approved payment entries', 'value' => (string) $paidCount],
                        ['label' => 'Pending payment approvals', 'value' => (string) $pendingPay],
                        ['label' => 'Petty expenses', 'value' => $this->money($pettyTotal).' PKR ('.$pettyCount.')'],
                        ['label' => 'Facility bills', 'value' => $this->money($billTotal).' PKR ('.$billCount.')'],
                        ['label' => 'Net (payments − petty − bills)', 'value' => $this->money($netOps).' PKR'],
                    ],
                ],
                [
                    'title' => 'OPERATIONS',
                    'kpis' => [
                        ['label' => 'VISITORS', 'value' => (string) $visitors],
                        ['label' => 'ATTENDANCE', 'value' => (string) $attendance],
                        ['label' => 'INVENTORY OUT', 'value' => (string) $invOut],
                    ],
                    'lines' => [
                        ['label' => 'Visitor check-ins', 'value' => (string) $visitors],
                        ['label' => 'Staff attendance marks', 'value' => (string) $attendance],
                        ['label' => 'Inventory stock-in', 'value' => (string) $invIn],
                        ['label' => 'Inventory stock-out / use', 'value' => (string) $invOut],
                    ],
                ],
            ],
            'sections' => [
                [
                    'title' => 'Admissions detail',
                    'columns' => ['Date', 'Patient code', 'Patient', 'Admission'],
                    'rows' => $admitRows,
                ],
                [
                    'title' => 'Discharges detail',
                    'columns' => ['Date', 'Patient code', 'Patient', 'Discharge'],
                    'rows' => $dischargeRows,
                ],
                [
                    'title' => 'Approved payments detail',
                    'columns' => ['Date', 'Payment', 'Patient code', 'Patient', 'Amount (PKR)', 'Method'],
                    'rows' => $payRows,
                ],
                [
                    'title' => 'Visitor check-ins (sample)',
                    'columns' => ['Check-in', 'Visitor', 'Patient code', 'Patient'],
                    'rows' => $visitorRows,
                ],
            ],
        ];
    }

    private function receptionistReport(Carbon $from, Carbon $to, User $user): array
    {
        $uid = (int) $user->id;
        $registered = Patient::query()->where('created_by', $uid)->whereBetween('created_at', [$from, $to])->count();
        $admitted = Admission::query()->where('created_by', $uid)->whereBetween('admitted_at', [$from, $to])->count();
        $pending = Patient::query()->where('created_by', $uid)->where('status', 'registered')->count();

        $regRows = Patient::query()
            ->where('created_by', $uid)
            ->whereBetween('created_at', [$from, $to])
            ->latest('created_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (Patient $p) => [
                $p->created_at?->format('d M Y') ?: '—',
                $p->patient_code ?: '—',
                $p->full_name ?: '—',
                $p->phone ?: '—',
                $p->status ?: '—',
            ])
            ->all();

        $admitRows = Admission::query()
            ->with('patient')
            ->where('created_by', $uid)
            ->whereBetween('admitted_at', [$from, $to])
            ->latest('admitted_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (Admission $a) => [
                $a->admitted_at?->format('d M Y') ?: '—',
                $a->patient?->patient_code ?: '—',
                $a->patient?->full_name ?: '—',
                $a->admission_code ?: '—',
            ])
            ->all();

        return [
            'summary' => [
                ['label' => 'My registrations', 'value' => (string) $registered],
                ['label' => 'My admissions', 'value' => (string) $admitted],
                ['label' => 'My pending registrations', 'value' => (string) $pending],
            ],
            'sections' => [
                [
                    'title' => 'My registrations',
                    'columns' => ['Date', 'Code', 'Name', 'Phone', 'Status'],
                    'rows' => $regRows,
                ],
                [
                    'title' => 'My admissions',
                    'columns' => ['Date', 'Patient code', 'Patient', 'Admission'],
                    'rows' => $admitRows,
                ],
            ],
        ];
    }

    private function gatekeeperReport(Carbon $from, Carbon $to, User $user): array
    {
        $uid = (int) $user->id;
        $visitors = VisitorLog::query()->where('created_by', $uid)->whereBetween('check_in_at', [$from, $to])->count();
        $attendance = StaffAttendance::query()->where('checked_in_by', $uid)->whereBetween('check_in_at', [$from, $to])->count();

        $visitorRows = VisitorLog::query()
            ->with('patient')
            ->where('created_by', $uid)
            ->whereBetween('check_in_at', [$from, $to])
            ->latest('check_in_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (VisitorLog $v) => [
                $v->check_in_at?->format('d M Y H:i') ?: '—',
                $v->visitor_name ?: '—',
                $v->patient?->patient_code ?: '—',
                $v->patient?->full_name ?: '—',
                $v->check_out_at?->format('d M Y H:i') ?: '—',
            ])
            ->all();

        $attRows = StaffAttendance::query()
            ->with('user')
            ->where('checked_in_by', $uid)
            ->whereBetween('check_in_at', [$from, $to])
            ->latest('check_in_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (StaffAttendance $a) => [
                $a->check_in_at?->format('d M Y H:i') ?: '—',
                $a->user?->name ?: '—',
                $a->user?->staff_code ?: '—',
                $a->check_out_at?->format('d M Y H:i') ?: '—',
            ])
            ->all();

        return [
            'summary' => [
                ['label' => 'My visitor check-ins', 'value' => (string) $visitors],
                ['label' => 'My attendance marks', 'value' => (string) $attendance],
            ],
            'sections' => [
                [
                    'title' => 'My visitor log',
                    'columns' => ['Check-in', 'Visitor', 'Patient code', 'Patient', 'Check-out'],
                    'rows' => $visitorRows,
                ],
                [
                    'title' => 'My staff attendance',
                    'columns' => ['Check-in', 'Staff', 'Code', 'Check-out'],
                    'rows' => $attRows,
                ],
            ],
        ];
    }

    private function doctorReport(Carbon $from, Carbon $to, string $slug, User $user): array
    {
        $uid = (int) $user->id;
        $rounds = DoctorRound::query()->where('created_by', $uid)->whereBetween('round_at', [$from, $to])->count();
        $rx = MedicinePrescription::query()->where('prescribed_by', $uid)->whereBetween('prescribed_at', [$from, $to])->count();
        $dischargeReq = Patient::query()->where('status', 'discharge_requested')->count();
        $discharged = Discharge::query()->where('created_by', $uid)->whereBetween('discharged_at', [$from, $to])->count();

        $roundRows = DoctorRound::query()
            ->with('patient')
            ->where('created_by', $uid)
            ->whereBetween('round_at', [$from, $to])
            ->latest('round_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (DoctorRound $r) => [
                $r->round_at?->format('d M Y H:i') ?: '—',
                $r->patient?->patient_code ?: '—',
                $r->patient?->full_name ?: '—',
                $r->round_type ?: '—',
                $r->status ?: '—',
            ])
            ->all();

        $rxRows = MedicinePrescription::query()
            ->with('patient')
            ->where('prescribed_by', $uid)
            ->whereBetween('prescribed_at', [$from, $to])
            ->latest('prescribed_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (MedicinePrescription $p) => [
                $p->prescribed_at?->format('d M Y') ?: '—',
                $p->prescription_code ?: '—',
                $p->patient?->patient_code ?: '—',
                $p->patient?->full_name ?: '—',
                $p->status ?: '—',
            ])
            ->all();

        $summary = [
            ['label' => 'My rounds', 'value' => (string) $rounds],
            ['label' => 'My prescriptions', 'value' => (string) $rx],
            ['label' => 'My discharges', 'value' => (string) $discharged],
        ];
        if (in_array($slug, ['consultant-psychiatrist', 'doctor'], true)) {
            $summary[] = ['label' => 'Discharge requests pending', 'value' => (string) $dischargeReq];
        }

        return [
            'summary' => $summary,
            'sections' => [
                [
                    'title' => 'My rounds',
                    'columns' => ['When', 'Patient code', 'Patient', 'Type', 'Status'],
                    'rows' => $roundRows,
                ],
                [
                    'title' => 'My prescriptions',
                    'columns' => ['Date', 'Code', 'Patient code', 'Patient', 'Status'],
                    'rows' => $rxRows,
                ],
            ],
        ];
    }

    private function nurseReport(Carbon $from, Carbon $to, User $user): array
    {
        $uid = (int) $user->id;
        $notesQ = NursingNote::query()->where('created_by', $uid)->whereBetween('recorded_at', [$from, $to]);
        $notes = (clone $notesQ)->count();
        $byCondition = (clone $notesQ)
            ->selectRaw('`condition` as condition_level, COUNT(*) as c')
            ->groupByRaw('`condition`')
            ->pluck('c', 'condition_level');

        $noteRows = NursingNote::query()
            ->with('patient')
            ->where('created_by', $uid)
            ->whereBetween('recorded_at', [$from, $to])
            ->latest('recorded_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (NursingNote $n) => [
                $n->recorded_at?->format('d M Y H:i') ?: '—',
                $n->patient?->patient_code ?: '—',
                $n->patient?->full_name ?: '—',
                $n->condition ?: 'normal',
                $n->shift ?: '—',
            ])
            ->all();

        $rxGiven = MedicinePrescription::query()
            ->where('dispensed_by', $uid)
            ->whereIn('status', ['dispensed', 'administered'])
            ->whereBetween('dispensed_at', [$from, $to])
            ->count();

        return [
            'summary' => [
                ['label' => 'My vitals / notes', 'value' => (string) $notes],
                ['label' => 'Normal notes', 'value' => (string) ($byCondition['normal'] ?? 0)],
                ['label' => 'Watch / critical notes', 'value' => (string) (
                    (int) ($byCondition['watch'] ?? 0)
                    + (int) ($byCondition['serious'] ?? 0)
                    + (int) ($byCondition['emergency'] ?? 0)
                )],
                ['label' => 'Medicines I marked given', 'value' => (string) $rxGiven],
            ],
            'sections' => [
                [
                    'title' => 'My vitals / nursing notes',
                    'columns' => ['When', 'Patient code', 'Patient', 'Condition', 'Shift'],
                    'rows' => $noteRows,
                ],
            ],
        ];
    }

    private function financeReport(Carbon $from, Carbon $to, User $user): array
    {
        $uid = (int) $user->id;
        $payments = Payment::query()
            ->where('created_by', $uid)
            ->where('approval_status', 'approved')
            ->whereBetween('paid_at', [$from, $to]);
        $paidTotal = (clone $payments)->sum('amount');
        $paidCount = (clone $payments)->count();
        $pendingPay = Payment::query()->where('created_by', $uid)->where('approval_status', 'pending')->count();

        $petty = PettyExpense::query()
            ->where('created_by', $uid)
            ->where('status', 'posted')
            ->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()]);
        $pettyTotal = (clone $petty)->sum('amount');
        $pettyCount = (clone $petty)->count();

        $bills = FacilityBill::query()
            ->where('created_by', $uid)
            ->whereBetween('bill_date', [$from->toDateString(), $to->toDateString()]);
        $billTotal = (clone $bills)->sum('amount');
        $billCount = (clone $bills)->count();

        $payRows = Payment::query()
            ->with('patient')
            ->where('created_by', $uid)
            ->where('approval_status', 'approved')
            ->whereBetween('paid_at', [$from, $to])
            ->latest('paid_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (Payment $p) => [
                $p->paid_at?->format('d M Y') ?: '—',
                $p->payment_code ?: '—',
                $p->patient?->patient_code ?: '—',
                $p->patient?->full_name ?: '—',
                $this->money($p->amount),
                $p->method ?: '—',
            ])
            ->all();

        return [
            'summary' => [
                ['label' => 'My approved payments', 'value' => (string) $paidCount],
                ['label' => 'My payment total (PKR)', 'value' => $this->money($paidTotal)],
                ['label' => 'My pending payments', 'value' => (string) $pendingPay],
                ['label' => 'My petty expenses', 'value' => (string) $pettyCount],
                ['label' => 'My petty total (PKR)', 'value' => $this->money($pettyTotal)],
                ['label' => 'My facility bills', 'value' => (string) $billCount],
                ['label' => 'My bills total (PKR)', 'value' => $this->money($billTotal)],
            ],
            'sections' => [
                [
                    'title' => 'My approved payments',
                    'columns' => ['Date', 'Payment', 'Patient code', 'Patient', 'Amount (PKR)', 'Method'],
                    'rows' => $payRows,
                ],
            ],
        ];
    }

    private function dispenserReport(Carbon $from, Carbon $to, User $user): array
    {
        $uid = (int) $user->id;
        $dispenses = MedicineDispense::query()->where('created_by', $uid)->whereBetween('dispensed_at', [$from, $to])->count();
        $rxDone = MedicinePrescription::query()
            ->where('dispensed_by', $uid)
            ->where('status', 'dispensed')
            ->whereBetween('dispensed_at', [$from, $to])
            ->count();
        $received = MedicineMovement::query()
            ->where('created_by', $uid)
            ->where('type', 'in')
            ->whereBetween('moved_at', [$from, $to])
            ->count();

        $dispRows = MedicineDispense::query()
            ->with(['patient', 'medicine'])
            ->where('created_by', $uid)
            ->whereBetween('dispensed_at', [$from, $to])
            ->latest('dispensed_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (MedicineDispense $d) => [
                $d->dispensed_at?->format('d M Y H:i') ?: '—',
                $d->patient?->patient_code ?: '—',
                $d->patient?->full_name ?: '—',
                $d->medicine?->name ?: '—',
                (string) ($d->quantity ?? '—'),
            ])
            ->all();

        return [
            'summary' => [
                ['label' => 'My dispense lines', 'value' => (string) $dispenses],
                ['label' => 'My prescriptions completed', 'value' => (string) $rxDone],
                ['label' => 'My stock receipts', 'value' => (string) $received],
            ],
            'sections' => [
                [
                    'title' => 'My dispenses',
                    'columns' => ['When', 'Patient code', 'Patient', 'Medicine', 'Qty'],
                    'rows' => $dispRows,
                ],
            ],
        ];
    }

    private function inventoryReport(Carbon $from, Carbon $to, User $user): array
    {
        return $this->inventoryStyleReport($from, $to, null, $user);
    }

    private function cookReport(Carbon $from, Carbon $to, User $user): array
    {
        return $this->inventoryStyleReport($from, $to, 'kitchen', $user);
    }

    private function canteenReport(Carbon $from, Carbon $to, User $user): array
    {
        $uid = (int) $user->id;
        $base = CanteenSale::query()
            ->where('created_by', $uid)
            ->where('status', 'posted')
            ->whereBetween('sold_at', [$from, $to]);

        $salesCount = (clone $base)->count();
        $totalAmount = (float) (clone $base)->sum('total_amount');
        $patientAmount = (float) (clone $base)->where('buyer_type', 'patient')->sum('total_amount');
        $staffAmount = (float) (clone $base)->where('buyer_type', 'staff')->sum('total_amount');
        $otherAmount = (float) (clone $base)->where('buyer_type', 'other')->sum('total_amount');

        $rows = (clone $base)
            ->with('items')
            ->latest('sold_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(function (CanteenSale $sale) {
                $items = $sale->items->map(fn ($line) => $line->item_name.'×'.$line->quantity)->implode(', ');

                return [
                    $sale->sold_at?->format('d M Y H:i') ?: '—',
                    $sale->sale_code ?: '—',
                    ucfirst((string) $sale->buyer_type),
                    $sale->buyer_name ?: '—',
                    $items !== '' ? $items : '—',
                    $this->money($sale->total_amount),
                ];
            })
            ->all();

        return [
            'summary' => [
                ['label' => 'Sales (khata)', 'value' => (string) $salesCount],
                ['label' => 'Total amount (PKR)', 'value' => $this->money($totalAmount)],
                ['label' => 'Patient cost (PKR)', 'value' => $this->money($patientAmount)],
                ['label' => 'Staff cost (PKR)', 'value' => $this->money($staffAmount)],
                ['label' => 'Other cost (PKR)', 'value' => $this->money($otherAmount)],
            ],
            'sections' => [
                [
                    'title' => 'Canteen khata (no payment at sale)',
                    'columns' => ['When', 'Sale', 'Type', 'Name', 'Items', 'Amount'],
                    'rows' => $rows,
                ],
            ],
        ];
    }

    private function inventoryStyleReport(Carbon $from, Carbon $to, ?string $department, User $user): array
    {
        $uid = (int) $user->id;
        $base = InventoryMovement::query()
            ->where('created_by', $uid)
            ->whereBetween('moved_at', [$from, $to]);
        if ($department) {
            $base->where('department', $department);
        }

        $in = (clone $base)->where('type', 'in')->count();
        $out = (clone $base)->where('type', 'out')->count();
        $waste = (clone $base)->whereIn('purpose', ['waste', 'discard'])->count();

        $rows = (clone $base)
            ->with('item')
            ->latest('moved_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (InventoryMovement $m) => [
                $m->moved_at?->format('d M Y') ?: '—',
                $m->movement_code ?: '—',
                $m->item?->name ?: '—',
                $m->type ?: '—',
                $m->purpose ?: '—',
                (string) ($m->quantity ?? '—').($m->unit ? ' '.$m->unit : ''),
                $m->department ?: '—',
            ])
            ->all();

        return [
            'summary' => [
                ['label' => 'My stock in', 'value' => (string) $in],
                ['label' => 'My stock out / use', 'value' => (string) $out],
                ['label' => 'My waste / discard', 'value' => (string) $waste],
            ],
            'sections' => [
                [
                    'title' => $department ? 'My kitchen stock movements' : 'My inventory movements',
                    'columns' => ['Date', 'Code', 'Item', 'Type', 'Purpose', 'Qty', 'Dept'],
                    'rows' => $rows,
                ],
            ],
        ];
    }

    private function psychologyReport(Carbon $from, Carbon $to, User $user): array
    {
        $uid = (int) $user->id;
        $sessions = PsychologySession::query()->where('created_by', $uid)->whereBetween('session_at', [$from, $to]);
        $count = (clone $sessions)->count();
        $done = (clone $sessions)->where('status', 'completed')->count();

        $rows = PsychologySession::query()
            ->with('patient')
            ->where('created_by', $uid)
            ->whereBetween('session_at', [$from, $to])
            ->latest('session_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (PsychologySession $s) => [
                $s->session_at?->format('d M Y H:i') ?: '—',
                $s->session_code ?: '—',
                $s->patient?->patient_code ?: '—',
                $s->patient?->full_name ?: '—',
                $s->status ?: '—',
            ])
            ->all();

        return [
            'summary' => [
                ['label' => 'My sessions', 'value' => (string) $count],
                ['label' => 'Marked done', 'value' => (string) $done],
            ],
            'sections' => [
                [
                    'title' => 'My psychology sessions',
                    'columns' => ['When', 'Code', 'Patient code', 'Patient', 'Status'],
                    'rows' => $rows,
                ],
            ],
        ];
    }

    private function maulanaReport(Carbon $from, Carbon $to, User $user): array
    {
        $uid = (int) $user->id;
        $sessions = MaulanaSession::query()->where('created_by', $uid)->whereBetween('session_at', [$from, $to]);
        $count = (clone $sessions)->count();
        $done = (clone $sessions)->where('status', 'completed')->count();

        $rows = MaulanaSession::query()
            ->with('patient')
            ->where('created_by', $uid)
            ->whereBetween('session_at', [$from, $to])
            ->latest('session_at')
            ->limit(self::ROW_LIMIT)
            ->get()
            ->map(fn (MaulanaSession $s) => [
                $s->session_at?->format('d M Y H:i') ?: '—',
                $s->session_code ?: '—',
                $s->patient?->patient_code ?: '—',
                $s->patient?->full_name ?: '—',
                $s->status ?: '—',
            ])
            ->all();

        return [
            'summary' => [
                ['label' => 'My guidance sessions', 'value' => (string) $count],
                ['label' => 'Marked done', 'value' => (string) $done],
            ],
            'sections' => [
                [
                    'title' => 'My spiritual guidance sessions',
                    'columns' => ['When', 'Code', 'Patient code', 'Patient', 'Status'],
                    'rows' => $rows,
                ],
            ],
        ];
    }

    /** @return list<int> */
    private function availableYearsForRole(User $user, string $slug): array
    {
        return $this->collectPeriodParts($user, $slug, 'YEAR');
    }

    /** @return list<int> */
    private function availableMonthsForRole(User $user, string $slug, int $year): array
    {
        return $this->collectPeriodParts($user, $slug, 'MONTH', $year);
    }

    /**
     * @return list<int>
     */
    private function collectPeriodParts(User $user, string $slug, string $part, ?int $year = null): array
    {
        $uid = (int) $user->id;
        $queries = match ($slug) {
            'admin' => [
                $this->yearQuery(Patient::query(), 'created_at', $part, $year),
                $this->yearQuery(Admission::query(), 'admitted_at', $part, $year),
                $this->yearQuery(Discharge::query(), 'discharged_at', $part, $year),
                $this->yearQuery(Payment::query(), 'paid_at', $part, $year),
                $this->yearQuery(VisitorLog::query(), 'check_in_at', $part, $year),
                $this->yearQuery(NursingNote::query(), 'recorded_at', $part, $year),
                $this->yearQuery(InventoryMovement::query(), 'moved_at', $part, $year),
            ],
            'receptionist' => [
                $this->yearQuery(Patient::query()->where('created_by', $uid), 'created_at', $part, $year),
                $this->yearQuery(Admission::query()->where('created_by', $uid), 'admitted_at', $part, $year),
            ],
            'gatekeeper' => [
                $this->yearQuery(VisitorLog::query()->where('created_by', $uid), 'check_in_at', $part, $year),
                $this->yearQuery(StaffAttendance::query()->where('checked_in_by', $uid), 'check_in_at', $part, $year),
            ],
            'consultant-psychiatrist', 'doctor', 'medical-officer' => [
                $this->yearQuery(DoctorRound::query()->where('created_by', $uid), 'round_at', $part, $year),
                $this->yearQuery(MedicinePrescription::query()->where('prescribed_by', $uid), 'prescribed_at', $part, $year),
                $this->yearQuery(Discharge::query()->where('created_by', $uid), 'discharged_at', $part, $year),
            ],
            'nurse' => [
                $this->yearQuery(NursingNote::query()->where('created_by', $uid), 'recorded_at', $part, $year),
                $this->yearQuery(MedicinePrescription::query()->where('dispensed_by', $uid), 'dispensed_at', $part, $year),
            ],
            'finance' => [
                $this->yearQuery(Payment::query()->where('created_by', $uid), 'paid_at', $part, $year),
                $this->yearQuery(PettyExpense::query()->where('created_by', $uid), 'expense_date', $part, $year),
                $this->yearQuery(FacilityBill::query()->where('created_by', $uid), 'bill_date', $part, $year),
            ],
            'dispenser', 'pharmacist' => [
                $this->yearQuery(MedicineDispense::query()->where('created_by', $uid), 'dispensed_at', $part, $year),
                $this->yearQuery(MedicineMovement::query()->where('created_by', $uid), 'moved_at', $part, $year),
                $this->yearQuery(MedicinePrescription::query()->where('dispensed_by', $uid), 'dispensed_at', $part, $year),
            ],
            'inventory-manager' => [
                $this->yearQuery(InventoryMovement::query()->where('created_by', $uid), 'moved_at', $part, $year),
            ],
            'cook' => [
                $this->yearQuery(
                    InventoryMovement::query()->where('created_by', $uid)->where('department', 'kitchen'),
                    'moved_at',
                    $part,
                    $year
                ),
            ],
            'canteen' => [
                $this->yearQuery(CanteenSale::query()->where('created_by', $uid)->where('status', 'posted'), 'sold_at', $part, $year),
            ],
            'clinical-psychologist' => [
                $this->yearQuery(PsychologySession::query()->where('created_by', $uid), 'session_at', $part, $year),
            ],
            'maulana' => [
                $this->yearQuery(MaulanaSession::query()->where('created_by', $uid), 'session_at', $part, $year),
            ],
            default => [],
        };

        $values = collect($queries)
            ->flatMap(fn ($q) => $q->pluck('v'))
            ->filter(fn ($v) => $v !== null && $v !== '')
            ->map(fn ($v) => (int) $v)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        return $values;
    }

    private function yearQuery($query, string $column, string $part, ?int $year = null)
    {
        $q = (clone $query)
            ->whereNotNull($column)
            ->selectRaw($part.'('.$column.') as v')
            ->distinct();

        if ($year !== null) {
            $q->whereYear($column, $year);
        }

        return $q;
    }

    private function money(mixed $amount): string
    {
        return number_format((float) $amount, 0, '.', ',');
    }
}
