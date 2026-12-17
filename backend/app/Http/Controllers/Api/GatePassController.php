<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GatePass;
use App\Models\User;
use App\Services\AppNotifier;
use App\Support\Audit;
use App\Support\SecureUpload;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GatePassController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 30), 1), 100);

        $query = GatePass::query()
            ->with([
                'staff:id,name,staff_code,attendance_code,role_id',
                'staff.role:id,name',
                'generator:id,name',
                'completer:id,name',
            ])
            ->orderByDesc('generated_at')
            ->orderByDesc('id');

        $yearRaw = strtolower(trim((string) $request->get('year', '')));
        $monthRaw = strtolower(trim((string) $request->get('month', '')));
        $dateRaw = trim((string) $request->get('date', ''));

        if ($dateRaw !== '') {
            try {
                $day = Carbon::parse($dateRaw)->toDateString();
                $query->whereDate('generated_at', $day);
            } catch (\Throwable) {
                // ignore invalid date
            }
        } else {
            if ($yearRaw !== '' && $yearRaw !== 'all') {
                $year = (int) $yearRaw;
                if ($year >= 2020 && $year <= 2100) {
                    $query->whereYear('generated_at', $year);
                }
            }
            if ($monthRaw !== '' && $monthRaw !== 'all' && $monthRaw !== 'none') {
                $month = (int) $monthRaw;
                if ($month >= 1 && $month <= 12) {
                    $query->whereMonth('generated_at', $month);
                }
            }
        }

        if ($status = trim((string) $request->get('status', ''))) {
            if (in_array($status, GatePass::STATUSES, true)) {
                $query->where('status', $status);
            }
        } else {
            $query->where('status', '!=', 'void');
        }

        if ($search = trim((string) $request->get('search', ''))) {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like) {
                $q->where('pass_code', 'like', $like)
                    ->orWhere('person_name', 'like', $like)
                    ->orWhere('staff_code', 'like', $like)
                    ->orWhere('attendance_code', 'like', $like)
                    ->orWhere('destination', 'like', $like)
                    ->orWhere('purpose', 'like', $like);
            });
        }

        $paginator = $query->paginate($perPage);

        $years = GatePass::query()
            ->whereNotNull('generated_at')
            ->selectRaw('DISTINCT YEAR(generated_at) as y')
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

        $countBase = GatePass::query()->where('status', '!=', 'void');
        if ($dateRaw !== '') {
            try {
                $countBase->whereDate('generated_at', Carbon::parse($dateRaw)->toDateString());
            } catch (\Throwable) {
            }
        } else {
            if ($yearRaw !== '' && $yearRaw !== 'all') {
                $y = (int) $yearRaw;
                if ($y >= 2020) {
                    $countBase->whereYear('generated_at', $y);
                }
            }
            if ($monthRaw !== '' && $monthRaw !== 'all' && $monthRaw !== 'none') {
                $m = (int) $monthRaw;
                if ($m >= 1 && $m <= 12) {
                    $countBase->whereMonth('generated_at', $m);
                }
            }
        }

        return response()->json([
            'data' => collect($paginator->items())->map(fn (GatePass $p) => $this->payload($p))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'available_years' => $years,
                'counts' => [
                    'pending' => (clone $countBase)->where('status', 'pending')->count(),
                    'issued' => (clone $countBase)->where('status', 'issued')->count(),
                    'completed' => (clone $countBase)->where('status', 'completed')->count(),
                ],
            ],
        ]);
    }

    public function lookupStaff(Request $request): JsonResponse
    {
        $data = $request->validate([
            'attendance_code' => ['required', 'string', 'size:4'],
        ]);

        $code = preg_replace('/\D+/', '', $data['attendance_code']) ?: '';
        if (strlen($code) !== 4) {
            return response()->json(['message' => 'Enter a valid 4-digit attendance ID.'], 422);
        }

        $staff = User::query()
            ->with('role:id,name')
            ->where('attendance_code', $code)
            ->where('is_active', true)
            ->first(['id', 'name', 'staff_code', 'attendance_code', 'role_id', 'monthly_salary']);

        if (! $staff) {
            return response()->json(['message' => 'No active staff found for this attendance ID.'], 404);
        }

        return response()->json([
            'data' => [
                'id' => $staff->id,
                'name' => $staff->name,
                'staff_code' => $staff->staff_code,
                'attendance_code' => $staff->attendance_code,
                'role_name' => $staff->role?->name,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->isAdmin($request->user())) {
            return response()->json(['message' => 'Only admin can generate gate passes.'], 403);
        }

        $data = $request->validate([
            'person_type' => ['required', Rule::in(GatePass::PERSON_TYPES)],
            'attendance_code' => ['nullable', 'string', 'size:4'],
            'person_name' => ['nullable', 'string', 'max:120'],
            'purpose' => ['nullable', 'string', 'max:200'],
            'destination' => ['nullable', 'string', 'max:200'],
            'vehicle_no' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $type = $data['person_type'];
        $staff = null;
        $personName = trim((string) ($data['person_name'] ?? ''));
        $attendanceCode = null;
        $staffCode = null;
        $roleName = null;
        $userId = null;

        if ($type === 'staff') {
            $code = preg_replace('/\D+/', '', (string) ($data['attendance_code'] ?? '')) ?: '';
            if (strlen($code) !== 4) {
                return response()->json(['message' => 'Staff attendance ID (4 digits) is required.'], 422);
            }
            $staff = User::query()
                ->with('role:id,name')
                ->where('attendance_code', $code)
                ->where('is_active', true)
                ->first();
            if (! $staff) {
                return response()->json(['message' => 'No active staff found for this attendance ID.'], 422);
            }
            $userId = $staff->id;
            $personName = (string) $staff->name;
            $attendanceCode = $staff->attendance_code;
            $staffCode = $staff->staff_code;
            $roleName = $staff->role?->name;
        } else {
            if ($personName === '') {
                $personName = 'Fill on slip';
            }
        }

        $pass = DB::transaction(function () use ($request, $type, $userId, $personName, $attendanceCode, $staffCode, $roleName, $data) {
            $year = (int) now()->year;
            $code = $this->nextCode($year);

            return GatePass::query()->create([
                'pass_code' => $code,
                'person_type' => $type,
                'user_id' => $userId,
                'person_name' => $personName,
                'attendance_code' => $attendanceCode,
                'staff_code' => $staffCode,
                'role_name' => $roleName,
                'purpose' => trim((string) ($data['purpose'] ?? '')) ?: null,
                'destination' => trim((string) ($data['destination'] ?? '')) ?: null,
                'vehicle_no' => trim((string) ($data['vehicle_no'] ?? '')) ?: null,
                'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
                'status' => 'pending',
                'generated_by' => $request->user()->id,
                'generated_at' => now(),
                'printed_at' => null,
            ]);
        });

        $pass->load(['staff.role', 'generator', 'completer']);

        Audit::log('gate_pass.generate', 'gate_pass', 'gate_pass', $pass->id, "Generated {$pass->pass_code}");

        return response()->json([
            'message' => 'Gate pass generated',
            'data' => $this->payload($pass),
        ], 201);
    }

    public function show(GatePass $gatePass): JsonResponse
    {
        $gatePass->load(['staff.role', 'generator', 'completer']);

        return response()->json(['data' => $this->payload($gatePass)]);
    }

    /** Admin Done: mark issued (print ready) and notify gatekeeper. No photo. */
    public function issue(Request $request, GatePass $gatePass): JsonResponse
    {
        if (! $this->isAdmin($request->user())) {
            return response()->json(['message' => 'Only admin can mark gate passes done.'], 403);
        }

        if ($gatePass->status === 'issued' || $gatePass->status === 'completed') {
            return response()->json([
                'message' => 'Already done.',
                'data' => $this->payload($gatePass->load(['staff.role', 'generator', 'completer'])),
            ]);
        }
        if ($gatePass->status !== 'pending') {
            return response()->json(['message' => 'Only pending gate passes can be marked done.'], 422);
        }

        $gatePass->update([
            'status' => 'issued',
            'printed_at' => now(),
        ]);

        $gatePass->load(['staff.role', 'generator', 'completer']);

        Audit::log('gate_pass.issue', 'gate_pass', 'gate_pass', $gatePass->id, "Issued {$gatePass->pass_code}");

        app(AppNotifier::class)->notifyRoleSlugs(
            ['gatekeeper'],
            'gate_pass.pending',
            'New gate pass',
            "{$gatePass->pass_code} — receive slip and upload photo",
            '/app/visitors?tab=gate-pass&pass_id='.$gatePass->id,
            [
                'gate_pass_id' => $gatePass->id,
                'pass_code' => $gatePass->pass_code,
            ],
            $request->user()->id
        );

        return response()->json([
            'message' => 'Marked done — print ready',
            'data' => $this->payload($gatePass),
        ]);
    }

    /** Gatekeeper: upload received gate-pass photo and mark completed. */
    public function complete(Request $request, GatePass $gatePass): JsonResponse
    {
        if (($request->user()?->role?->slug ?? '') !== 'gatekeeper') {
            return response()->json(['message' => 'Only gatekeeper can upload the gate-pass photo.'], 403);
        }

        if ($gatePass->status === 'completed') {
            return response()->json([
                'message' => 'Already completed.',
                'data' => $this->payload($gatePass->load(['staff.role', 'generator', 'completer'])),
            ]);
        }
        if ($gatePass->status !== 'issued') {
            return response()->json(['message' => 'Wait until admin marks the gate pass done.'], 422);
        }

        $request->validate([
            'photo' => SecureUpload::imageRules(true),
        ], SecureUpload::maxMessages(['photo' => 'Photo']));

        $path = SecureUpload::storeImage($request->file('photo'), 'gate-pass-photos', 'gp_');

        $gatePass->update([
            'status' => 'completed',
            'exit_photo_path' => $path,
            'completed_by' => $request->user()->id,
            'completed_at' => now(),
        ]);

        $gatePass->load(['staff.role', 'generator', 'completer']);

        Audit::log('gate_pass.complete', 'gate_pass', 'gate_pass', $gatePass->id, "Completed {$gatePass->pass_code}");

        app(AppNotifier::class)->notifyRoleSlugs(
            ['admin'],
            'gate_pass.completed',
            'Gate pass cleared',
            "{$gatePass->pass_code} — photo uploaded at gate",
            '/app/admin/gate-pass?pass_id='.$gatePass->id,
            [
                'gate_pass_id' => $gatePass->id,
                'pass_code' => $gatePass->pass_code,
            ],
            $request->user()->id
        );

        return response()->json([
            'message' => 'Gate pass photo saved',
            'data' => $this->payload($gatePass),
        ]);
    }

    private function payload(GatePass $pass): array
    {
        return [
            'id' => $pass->id,
            'pass_code' => $pass->pass_code,
            'person_type' => $pass->person_type,
            'person_name' => $pass->person_name,
            'attendance_code' => $pass->attendance_code,
            'staff_code' => $pass->staff_code,
            'role_name' => $pass->role_name ?: $pass->staff?->role?->name,
            'purpose' => $pass->purpose,
            'destination' => $pass->destination,
            'vehicle_no' => $pass->vehicle_no,
            'notes' => $pass->notes,
            'status' => $pass->status,
            'exit_photo_url' => SecureUpload::url($pass->exit_photo_path),
            'generated_at' => $pass->generated_at?->toDateTimeString(),
            'generated_at_label' => $pass->generated_at?->format('d M Y, h:i a'),
            'printed_at' => $pass->printed_at?->toDateTimeString(),
            'completed_at' => $pass->completed_at?->toDateTimeString(),
            'completed_at_label' => $pass->completed_at?->format('d M Y, h:i a'),
            'generated_by_name' => $pass->generator?->name,
            'completed_by_name' => $pass->completer?->name,
            'org' => 'Jadeed Rifah Rehab & Care Center',
        ];
    }

    private function nextCode(int $year): string
    {
        $prefix = sprintf('GP-%04d-', $year);
        $latest = GatePass::query()
            ->where('pass_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('pass_code');
        $next = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function isAdmin($user): bool
    {
        return ($user?->role?->slug ?? '') === 'admin';
    }
}
