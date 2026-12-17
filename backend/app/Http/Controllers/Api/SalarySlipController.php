<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OpdSlip;
use App\Models\SalarySlip;
use App\Models\StaffAttendance;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SalarySlipController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 50), 1), 100);
        [$yearFilter, $monthFilter, $yearMeta, $monthMeta] = $this->resolvePeriodFilters($request);

        $query = SalarySlip::query()
            ->with([
                'staff:id,name,staff_code,role_id,monthly_salary',
                'staff.role:id,name,slug',
                'creator:id,name',
                'payer:id,name',
            ])
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'paid' THEN 1 ELSE 2 END")
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->orderBy('id');

        if ($yearFilter !== null) {
            $query->where('year', $yearFilter);
        }
        if ($monthFilter !== null) {
            $query->where('month', $monthFilter);
        }

        if ($status = trim((string) $request->get('status', ''))) {
            $query->where('status', $status);
        } else {
            $query->where('status', '!=', 'void');
        }

        if ($search = trim((string) $request->get('search', ''))) {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like) {
                $q->where('slip_code', 'like', $like)
                    ->orWhereHas('staff', function ($u) use ($like) {
                        $u->where('name', 'like', $like)
                            ->orWhere('staff_code', 'like', $like);
                    });
            });
        }

        $paginator = $query->paginate($perPage);
        $canGenerate = $yearFilter !== null && $monthFilter !== null;
        $missingStaff = $canGenerate ? $this->missingActiveStaff($yearFilter, $monthFilter) : collect();
        $staffList = $this->activeStaffWithSlipFlag($yearFilter, $monthFilter);
        $currentYear = (int) now()->year;
        $yearsFromDb = SalarySlip::query()
            ->select('year')
            ->distinct()
            ->orderBy('year')
            ->pluck('year')
            ->map(fn ($y) => (int) $y)
            ->all();
        $availableYears = collect($yearsFromDb)
            ->push($currentYear)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $countBase = SalarySlip::query()->whereIn('status', ['pending', 'paid']);
        if ($yearFilter !== null) {
            $countBase->where('year', $yearFilter);
        }
        if ($monthFilter !== null) {
            $countBase->where('month', $monthFilter);
        }

        return response()->json([
            'data' => collect($paginator->items())->map(fn (SalarySlip $s) => $this->payload($s)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'year' => $yearMeta,
                'month' => $monthMeta,
                'available_years' => $availableYears,
                'counts' => [
                    'pending' => (clone $countBase)->where('status', 'pending')->count(),
                    'paid' => (clone $countBase)->where('status', 'paid')->count(),
                ],
                'can_generate_all' => $canGenerate && $missingStaff->isNotEmpty(),
                'missing_staff' => $missingStaff->map(fn (User $u) => [
                    'id' => $u->id,
                    'label' => trim(($u->name ?: 'Staff').($u->staff_code ? ' · '.$u->staff_code : '')),
                    'name' => $u->name,
                    'staff_code' => $u->staff_code,
                    'monthly_salary' => (float) ($u->monthly_salary ?? 0),
                ])->values()->all(),
                'staff_list' => $staffList,
            ],
        ]);
    }

    public function show(Request $request, SalarySlip $salarySlip): JsonResponse
    {
        $salarySlip->load(['staff.role', 'creator', 'payer']);

        return response()->json([
            'data' => $this->payload($salarySlip, $request->boolean('attendance')),
        ]);
    }

    /** Admin: generate slips for all active staff, or one staff (user_id). */
    public function generate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $year = (int) $data['year'];
        $month = (int) $data['month'];
        $oneId = ! empty($data['user_id']) ? (int) $data['user_id'] : null;

        $staffQuery = User::query()
            ->with('role:id,slug,name')
            ->where('is_active', true)
            ->orderBy('name');

        if ($oneId) {
            $staffQuery->where('id', $oneId);
        }

        $staff = $staffQuery->get();

        if ($staff->isEmpty()) {
            return response()->json([
                'message' => $oneId ? 'Staff not found or inactive.' : 'No active staff found.',
            ], 422);
        }

        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($staff, $year, $month, $request, &$created, &$skipped) {
            foreach ($staff as $user) {
                $existing = SalarySlip::query()
                    ->where('user_id', $user->id)
                    ->where('year', $year)
                    ->where('month', $month)
                    ->first();

                // Never recreate or reset paid/pending slips
                if ($existing && in_array($existing->status, ['pending', 'paid'], true)) {
                    $skipped++;
                    continue;
                }

                $basic = round((float) $user->monthly_salary, 2);
                $opdEarnings = $this->opdEarningsFor($user->id, $year, $month);
                $net = round(max(0, $basic + $opdEarnings), 2);

                // Unique (user_id, year, month) — revive void row instead of insert
                if ($existing && $existing->status === 'void') {
                    $existing->update([
                        'basic_salary' => $basic,
                        'allowances' => 0,
                        'opd_earnings' => $opdEarnings,
                        'deductions' => 0,
                        'net_salary' => $net,
                        'working_days' => 30,
                        'status' => 'pending',
                        'payment_method' => null,
                        'paid_at' => null,
                        'paid_by' => null,
                        'notes' => null,
                        'created_by' => $request->user()->id,
                    ]);
                    $created++;
                    continue;
                }

                SalarySlip::query()->create([
                    'slip_code' => $this->nextCode($year, $month),
                    'user_id' => $user->id,
                    'year' => $year,
                    'month' => $month,
                    'basic_salary' => $basic,
                    'allowances' => 0,
                    'opd_earnings' => $opdEarnings,
                    'deductions' => 0,
                    'net_salary' => $net,
                    'working_days' => 30,
                    'status' => 'pending',
                    'created_by' => $request->user()->id,
                ]);
                $created++;
            }
        });

        if ($created > 0) {
            Audit::log(
                'salary.generate',
                'salary',
                'salary_slip',
                null,
                $oneId
                    ? "Generated salary slip for user {$oneId} ({$year}-{$month})"
                    : "Generated {$created} salary slips for {$year}-{$month}"
            );
        }

        if ($oneId && $created === 0 && $skipped > 0) {
            return response()->json([
                'message' => 'Slip already exists for this staff this month.',
                'meta' => [
                    'created' => 0,
                    'skipped' => $skipped,
                    'year' => $year,
                    'month' => $month,
                ],
            ], 422);
        }

        return response()->json([
            'message' => $created > 0
                ? ($oneId
                    ? 'Staff slip created'
                    : "Created {$created} salary slip".($created === 1 ? '' : 's').($skipped ? " ({$skipped} already existed)" : ''))
                : ($skipped ? 'All slips for this month already exist.' : 'Nothing to create.'),
            'meta' => [
                'created' => $created,
                'skipped' => $skipped,
                'year' => $year,
                'month' => $month,
                'can_generate_all' => $this->missingActiveStaff($year, $month)->isNotEmpty(),
            ],
        ], $created > 0 ? 201 : 200);
    }

    /** Active staff still missing a non-void slip for the month. */
    private function missingActiveStaff(int $year, int $month)
    {
        $active = User::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'staff_code', 'monthly_salary']);

        $have = SalarySlip::query()
            ->where('year', $year)
            ->where('month', $month)
            ->whereIn('status', ['pending', 'paid'])
            ->pluck('user_id')
            ->all();

        $haveSet = array_fill_keys($have, true);

        return $active->filter(fn (User $u) => ! isset($haveSet[$u->id]))->values();
    }

    /**
     * Resolve year/month filters.
     * year=all → no year filter; month forced to none.
     * month=all|none → no month filter.
     *
     * @return array{0: ?int, 1: ?int, 2: int|string, 3: int|string}
     */
    private function resolvePeriodFilters(Request $request): array
    {
        $yearRaw = strtolower(trim((string) $request->get('year', (string) now()->year)));
        $monthRaw = strtolower(trim((string) $request->get('month', (string) now()->month)));

        $allYears = $yearRaw === 'all' || $yearRaw === '0';
        if ($allYears) {
            return [null, null, 'all', 'none'];
        }

        $year = (int) $yearRaw;
        if ($year < 2020 || $year > 2100) {
            $year = (int) now()->year;
        }

        $allMonths = in_array($monthRaw, ['all', 'none', '0', ''], true);
        if ($allMonths) {
            return [$year, null, $year, 'all'];
        }

        $month = (int) $monthRaw;
        if ($month < 1 || $month > 12) {
            $month = (int) now()->month;
        }

        return [$year, $month, $year, $month];
    }

    /** Active staff with slip flag/status/amounts for period (month, year, or all). */
    private function activeStaffWithSlipFlag(?int $year, ?int $month): array
    {
        $slipsQuery = SalarySlip::query()
            ->whereIn('status', ['pending', 'paid'])
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->orderByDesc('id');

        if ($year !== null) {
            $slipsQuery->where('year', $year);
        }
        if ($month !== null) {
            $slipsQuery->where('month', $month);
        }

        $grouped = $slipsQuery
            ->get(['id', 'user_id', 'status', 'basic_salary', 'allowances', 'deductions', 'net_salary', 'paid_at', 'year', 'month'])
            ->groupBy(fn (SalarySlip $s) => (int) $s->user_id);

        return User::query()
            ->with('role:id,name')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'staff_code', 'monthly_salary', 'role_id'])
            ->map(function (User $u) use ($grouped, $month) {
                $base = (float) ($u->monthly_salary ?? 0);
                $userSlips = $grouped->get((int) $u->id) ?? collect();
                $latest = $userSlips->first();
                $hasSlip = $userSlips->isNotEmpty();
                $hasPending = $userSlips->contains(fn (SalarySlip $s) => $s->status === 'pending');
                $status = ! $hasSlip ? null : ($hasPending ? 'pending' : 'paid');
                $net = $hasSlip ? round((float) $userSlips->sum('net_salary'), 2) : 0.0;
                $singleMonth = $month !== null;

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'staff_code' => $u->staff_code,
                    'role_name' => $u->role?->name,
                    'monthly_salary' => $base,
                    'has_slip' => $hasSlip,
                    'slip_id' => $latest?->id,
                    'slip_status' => $status,
                    'paid_at' => $latest?->paid_at?->toDateTimeString(),
                    'basic_salary' => $latest ? (float) $latest->basic_salary : $base,
                    'allowances' => $singleMonth && $latest ? (float) $latest->allowances : ($hasSlip ? round((float) $userSlips->sum('allowances'), 2) : 0.0),
                    'deductions' => $singleMonth && $latest ? (float) $latest->deductions : ($hasSlip ? round((float) $userSlips->sum('deductions'), 2) : 0.0),
                    'net_salary' => $net,
                ];
            })
            ->values()
            ->all();
    }

    public function update(Request $request, SalarySlip $salarySlip): JsonResponse
    {
        if ($salarySlip->status !== 'pending') {
            return response()->json(['message' => 'Only pending slips can be edited.'], 422);
        }

        $data = $request->validate([
            'basic_salary' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'allowances' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'opd_earnings' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'deductions' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $basic = array_key_exists('basic_salary', $data)
            ? round((float) $data['basic_salary'], 2)
            : (float) $salarySlip->basic_salary;
        $allowances = array_key_exists('allowances', $data)
            ? round((float) $data['allowances'], 2)
            : (float) $salarySlip->allowances;
        $opdEarnings = array_key_exists('opd_earnings', $data)
            ? round((float) $data['opd_earnings'], 2)
            : (float) ($salarySlip->opd_earnings ?? 0);
        $deductions = array_key_exists('deductions', $data)
            ? round((float) $data['deductions'], 2)
            : (float) $salarySlip->deductions;
        $net = round(max(0, $basic + $allowances + $opdEarnings - $deductions), 2);

        $salarySlip->update([
            'basic_salary' => $basic,
            'allowances' => $allowances,
            'opd_earnings' => $opdEarnings,
            'deductions' => $deductions,
            'net_salary' => $net,
            'notes' => array_key_exists('notes', $data) ? ($data['notes'] ?: null) : $salarySlip->notes,
        ]);

        Audit::log('salary.update', 'salary', 'salary_slip', $salarySlip->id, "Updated {$salarySlip->slip_code}");

        return response()->json([
            'message' => 'Slip updated',
            'data' => $this->payload($salarySlip->fresh()->load(['staff.role', 'creator', 'payer']), true),
        ]);
    }

    /** Admin: mark paid after giving cash/bank. */
    public function markPaid(Request $request, SalarySlip $salarySlip): JsonResponse
    {
        if ($salarySlip->status === 'paid') {
            return response()->json([
                'message' => 'Already marked paid.',
                'data' => $this->payload($salarySlip->load(['staff.role', 'creator', 'payer']), true),
            ]);
        }
        if ($salarySlip->status !== 'pending') {
            return response()->json(['message' => 'Only pending slips can be marked paid.'], 422);
        }

        $data = $request->validate([
            'payment_method' => ['nullable', 'string', Rule::in(['cash', 'bank', 'other'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $salarySlip->update([
            'status' => 'paid',
            'paid_at' => now(),
            'paid_by' => $request->user()->id,
            'payment_method' => $data['payment_method'] ?? 'cash',
            'notes' => array_key_exists('notes', $data) && $data['notes'] !== null
                ? ($data['notes'] ?: null)
                : $salarySlip->notes,
        ]);

        Audit::log('salary.paid', 'salary', 'salary_slip', $salarySlip->id, "Paid {$salarySlip->slip_code}");

        return response()->json([
            'message' => 'Marked as paid',
            'data' => $this->payload($salarySlip->fresh()->load(['staff.role', 'creator', 'payer']), true),
        ]);
    }

    public function void(Request $request, SalarySlip $salarySlip): JsonResponse
    {
        if ($salarySlip->status === 'paid') {
            return response()->json(['message' => 'Paid slips cannot be voided.'], 422);
        }
        if ($salarySlip->status === 'void') {
            return response()->json(['message' => 'Already void.'], 200);
        }

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $salarySlip->update([
            'status' => 'void',
            'notes' => trim(($salarySlip->notes ? $salarySlip->notes."\n" : '').'Void: '.($data['reason'] ?? 'voided')),
        ]);

        Audit::log('salary.void', 'salary', 'salary_slip', $salarySlip->id, "Voided {$salarySlip->slip_code}");

        return response()->json([
            'message' => 'Slip voided',
            'data' => $this->payload($salarySlip->fresh()->load(['staff.role', 'creator', 'payer'])),
        ]);
    }

    private function payload(SalarySlip $slip, bool $withAttendance = false): array
    {
        $period = Carbon::create((int) $slip->year, (int) $slip->month, 1);

        $data = [
            'id' => $slip->id,
            'slip_code' => $slip->slip_code,
            'year' => (int) $slip->year,
            'month' => (int) $slip->month,
            'period_label' => $period->format('F Y'),
            'basic_salary' => (float) $slip->basic_salary,
            'allowances' => (float) $slip->allowances,
            'opd_earnings' => (float) ($slip->opd_earnings ?? 0),
            'deductions' => (float) $slip->deductions,
            'net_salary' => (float) $slip->net_salary,
            'working_days' => (int) $slip->working_days,
            'status' => $slip->status,
            'payment_method' => $slip->payment_method,
            'paid_at' => $slip->paid_at?->toDateTimeString(),
            'paid_at_label' => $slip->paid_at?->format('d M Y, h:i a'),
            'notes' => $slip->notes,
            'staff' => [
                'id' => $slip->staff?->id,
                'name' => $slip->staff?->name,
                'staff_code' => $slip->staff?->staff_code,
                'role_name' => $slip->staff?->role?->name,
            ],
            'created_by_name' => $slip->creator?->name,
            'paid_by_name' => $slip->payer?->name,
        ];

        if ($withAttendance && $slip->user_id) {
            $data['attendance'] = $this->attendanceForMonth(
                (int) $slip->user_id,
                (int) $slip->year,
                (int) $slip->month
            );
        }

        return $data;
    }

    /**
     * Gate check-in days for the month (info only — does not change salary).
     *
     * @return array{days_in_month: int, present_count: int, absent_count: int, upcoming_count: int, days: list<array<string, mixed>>}
     */
    private function attendanceForMonth(int $userId, int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1)->startOfDay();
        $end = $start->copy()->endOfMonth();
        $today = now()->startOfDay();

        $marked = StaffAttendance::query()
            ->where('user_id', $userId)
            ->whereBetween('attendance_date', [$start->toDateString(), $end->toDateString()])
            ->get(['attendance_date', 'check_in_at'])
            ->keyBy(fn (StaffAttendance $a) => $a->attendance_date?->format('Y-m-d'));

        $days = [];
        $present = 0;
        $absent = 0;
        $upcoming = 0;
        $daysInMonth = $start->daysInMonth;

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $d = $start->copy()->day($day);
            $key = $d->format('Y-m-d');
            $row = $marked->get($key);
            if ($row) {
                $present++;
                $days[] = [
                    'date' => $key,
                    'label' => $d->format('d M'),
                    'weekday' => $d->format('D'),
                    'status' => 'present',
                    'status_label' => 'Present',
                    'check_in_label' => $row->check_in_at?->format('h:i a'),
                ];
            } elseif ($d->gt($today)) {
                $upcoming++;
                $days[] = [
                    'date' => $key,
                    'label' => $d->format('d M'),
                    'weekday' => $d->format('D'),
                    'status' => 'upcoming',
                    'status_label' => '—',
                    'check_in_label' => null,
                ];
            } else {
                $absent++;
                $days[] = [
                    'date' => $key,
                    'label' => $d->format('d M'),
                    'weekday' => $d->format('D'),
                    'status' => 'absent',
                    'status_label' => 'Absent',
                    'check_in_label' => null,
                ];
            }
        }

        return [
            'days_in_month' => $daysInMonth,
            'present_count' => $present,
            'absent_count' => $absent,
            'upcoming_count' => $upcoming,
            'days' => $days,
        ];
    }

    private function nextCode(int $year, int $month): string
    {
        $prefix = sprintf('SS-%04d%02d-', $year, $month);
        $latest = SalarySlip::query()
            ->where('slip_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('slip_code');
        $next = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        return $prefix.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }

    /** Paid OPD doctor share for the salary month (50% of fee). */
    private function opdEarningsFor(int $userId, int $year, int $month): float
    {
        return round((float) OpdSlip::query()
            ->where('doctor_user_id', $userId)
            ->where('status', 'paid')
            ->whereYear('paid_at_opd', $year)
            ->whereMonth('paid_at_opd', $month)
            ->sum('doctor_share'), 2);
    }
}
