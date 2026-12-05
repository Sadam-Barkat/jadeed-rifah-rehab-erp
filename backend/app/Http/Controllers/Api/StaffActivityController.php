<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admission;
use App\Models\DoctorRound;
use App\Models\InventoryMovement;
use App\Models\MaulanaSession;
use App\Models\MedicinePrescription;
use App\Models\NursingNote;
use App\Models\Patient;
use App\Models\PsychologySession;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class StaffActivityController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        if (($user->role?->slug ?? '') !== 'admin') {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $from = Carbon::parse($request->get('from', now()->toDateString()))->startOfDay();
        $to = Carbon::parse($request->get('to', now()->toDateString()))->endOfDay();
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        $payload = Cache::remember(
            'staff-activity:summary:'.$from->toDateString().':'.$to->toDateString(),
            45,
            function () use ($from, $to) {
                return [
                    'title' => 'Staff activity',
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'cards' => [
                        $this->roundsCard($from, $to),
                        $this->prescriptionsCard($from, $to),
                        $this->medsGivenCard($from, $to),
                        $this->vitalsCard($from, $to),
                        $this->psychologyCard($from, $to),
                        $this->guidanceCard($from, $to),
                        $this->kitchenCard($from, $to),
                        $this->receptionCard($from, $to),
                    ],
                    'gaps' => $this->careGaps(),
                ];
            }
        );

        return response()->json(['data' => $payload]);
    }

    private function roundsCard(Carbon $from, Carbon $to): array
    {
        $query = DoctorRound::query()
            ->with(['doctor:id,full_name', 'patient:id,first_name,last_name,patient_code'])
            ->whereBetween('round_at', [$from, $to])
            ->orderByDesc('round_at');

        $rows = (clone $query)->limit(80)->get();
        $count = (clone $query)->count();
        $last = $rows->first();

        return $this->card(
            'rounds',
            'Doctor rounds',
            $count,
            $last?->round_at,
            'blue',
            ['When', 'Doctor', 'Patient', 'Type'],
            $rows->map(fn (DoctorRound $r) => [
                $this->fmtDt($r->round_at),
                $r->doctor?->full_name ?: '—',
                $this->patientLabel($r->patient),
                $r->round_type ?: '—',
            ])->all()
        );
    }

    private function prescriptionsCard(Carbon $from, Carbon $to): array
    {
        $query = MedicinePrescription::query()
            ->with(['doctor:id,full_name', 'patient:id,first_name,last_name,patient_code', 'prescriber:id,name'])
            ->whereBetween('prescribed_at', [$from, $to])
            ->orderByDesc('prescribed_at');

        $rows = (clone $query)->limit(80)->get();
        $count = (clone $query)->count();
        $pending = MedicinePrescription::query()->where('status', 'pending')->count();
        $last = $rows->first();

        $card =             $this->card(
            'prescriptions',
            'Prescriptions',
            $count,
            $last?->prescribed_at,
            'blue',
            ['When', 'Doctor', 'Patient', 'Status'],
            $rows->map(fn (MedicinePrescription $rx) => [
                $this->fmtDt($rx->prescribed_at),
                $rx->doctor?->full_name ?: ($rx->prescriber?->name ?: '—'),
                $this->patientLabel($rx->patient),
                $rx->status ?: '—',
            ])->all()
        );
        $card['meta'] = trim(($card['meta'] ? $card['meta'].' · ' : '')."Pending fulfill: {$pending}");

        return $card;
    }

    private function medsGivenCard(Carbon $from, Carbon $to): array
    {
        $givenQuery = MedicinePrescription::query()
            ->with(['patient:id,first_name,last_name,patient_code', 'administeredBy:id,name', 'nurse:id,name'])
            ->where('status', 'administered')
            ->whereBetween('administered_at', [$from, $to])
            ->orderByDesc('administered_at');

        $rows = (clone $givenQuery)->limit(80)->get();
        $count = (clone $givenQuery)->count();
        $awaiting = MedicinePrescription::query()->where('status', 'dispensed')->count();
        $last = $rows->first();

        $card = $this->card(
            'meds_given',
            'Meds given',
            $count,
            $last?->administered_at,
            'green',
            ['When', 'Nurse', 'Patient', 'Code'],
            $rows->map(fn (MedicinePrescription $rx) => [
                $this->fmtDt($rx->administered_at),
                $rx->administeredBy?->name ?: ($rx->nurse?->name ?: '—'),
                $this->patientLabel($rx->patient),
                $rx->prescription_code ?: '—',
            ])->all()
        );
        $card['meta'] = trim(($card['meta'] ? $card['meta'].' · ' : '')."Awaiting nurse: {$awaiting}");

        return $card;
    }

    private function vitalsCard(Carbon $from, Carbon $to): array
    {
        $query = NursingNote::query()
            ->with(['patient:id,first_name,last_name,patient_code', 'creator:id,name'])
            ->whereBetween('recorded_at', [$from, $to])
            ->orderByDesc('recorded_at');

        $rows = (clone $query)->limit(80)->get();
        $count = (clone $query)->count();
        $attention = (clone $query)->whereIn('condition', ['watch', 'serious', 'emergency'])->count();
        $last = $rows->first();

        $card = $this->card(
            'vitals',
            'Vitals',
            $count,
            $last?->recorded_at,
            'orange',
            ['When', 'Nurse', 'Patient', 'Condition'],
            $rows->map(fn (NursingNote $n) => [
                $this->fmtDt($n->recorded_at),
                $n->creator?->name ?: '—',
                $this->patientLabel($n->patient),
                $n->condition ?: '—',
            ])->all()
        );
        if ($attention > 0) {
            $card['meta'] = trim(($card['meta'] ? $card['meta'].' · ' : '')."Needs attention: {$attention}");
            $card['alert'] = true;
        }

        return $card;
    }

    private function psychologyCard(Carbon $from, Carbon $to): array
    {
        $completedQuery = PsychologySession::query()
            ->with(['patient:id,first_name,last_name,patient_code', 'creator:id,name'])
            ->where('status', 'completed')
            ->whereBetween('session_at', [$from, $to])
            ->orderByDesc('session_at');

        $rows = (clone $completedQuery)->limit(80)->get();
        $count = (clone $completedQuery)->count();
        $upcoming = PsychologySession::query()
            ->whereNotNull('next_session_date')
            ->whereDate('next_session_date', '>=', now()->toDateString())
            ->count();
        $last = $rows->first();

        $card = $this->card(
            'psychology',
            'Psychology sessions',
            $count,
            $last?->session_at,
            'purple',
            ['When', 'Staff', 'Patient', 'Type'],
            $rows->map(fn (PsychologySession $s) => [
                $this->fmtDt($s->session_at),
                $s->creator?->name ?: '—',
                $this->patientLabel($s->patient),
                $s->session_type ?: '—',
            ])->all()
        );
        $card['meta'] = trim(($card['meta'] ? $card['meta'].' · ' : '')."Upcoming: {$upcoming}");

        return $card;
    }

    private function guidanceCard(Carbon $from, Carbon $to): array
    {
        $completedQuery = MaulanaSession::query()
            ->with(['patient:id,first_name,last_name,patient_code', 'creator:id,name'])
            ->where('status', 'completed')
            ->whereBetween('session_at', [$from, $to])
            ->orderByDesc('session_at');

        $rows = (clone $completedQuery)->limit(80)->get();
        $count = (clone $completedQuery)->count();
        $upcoming = MaulanaSession::query()
            ->whereNotNull('next_session_date')
            ->whereDate('next_session_date', '>=', now()->toDateString())
            ->count();
        $last = $rows->first();

        $card =             $this->card(
            'guidance',
            'Spiritual guidance',
            $count,
            $last?->session_at,
            'purple',
            ['When', 'Staff', 'Patient', 'Type'],
            $rows->map(fn (MaulanaSession $s) => [
                $this->fmtDt($s->session_at),
                $s->creator?->name ?: '—',
                $this->patientLabel($s->patient),
                $s->session_type ?: '—',
            ])->all()
        );
        $card['meta'] = trim(($card['meta'] ? $card['meta'].' · ' : '')."Upcoming: {$upcoming}");

        return $card;
    }

    private function kitchenCard(Carbon $from, Carbon $to): array
    {
        $query = InventoryMovement::query()
            ->with(['item:id,name,item_code,unit', 'creator:id,name'])
            ->where('purpose', 'kitchen_use')
            ->whereBetween('moved_at', [$from, $to])
            ->orderByDesc('moved_at');

        $rows = (clone $query)->limit(80)->get();
        $count = (clone $query)->count();
        $last = $rows->first();

        return             $this->card(
            'kitchen',
            'Kitchen use',
            $count,
            $last?->moved_at,
            'orange',
            ['When', 'Cook', 'Item', 'Qty'],
            $rows->map(function (InventoryMovement $m) {
                $unit = $m->unit ?: ($m->item?->unit ?: '');
                $qty = $m->quantity !== null ? trim($m->quantity.' '.$unit) : '—';

                return [
                    $this->fmtDt($m->moved_at),
                    $m->creator?->name ?: '—',
                    $m->item?->name ?: '—',
                    $qty ?: '—',
                ];
            })->all()
        );
    }

    private function receptionCard(Carbon $from, Carbon $to): array
    {
        $requests = Patient::query()
            ->whereBetween('created_at', [$from, $to])
            ->orderByDesc('created_at')
            ->limit(40)
            ->get(['id', 'first_name', 'last_name', 'patient_code', 'status', 'created_at']);

        $admits = Admission::query()
            ->with(['patient:id,first_name,last_name,patient_code'])
            ->where('status', 'active')
            ->whereBetween('admitted_at', [$from, $to])
            ->orderByDesc('admitted_at')
            ->limit(40)
            ->get();

        $requestCount = Patient::query()->whereBetween('created_at', [$from, $to])->count();
        $admitCount = Admission::query()
            ->where('status', 'active')
            ->whereBetween('admitted_at', [$from, $to])
            ->count();

        $rows = [];
        foreach ($requests as $p) {
            $rows[] = [
                $this->fmtDt($p->created_at),
                'New request',
                $this->patientLabel($p),
                $p->status ?: '—',
            ];
        }
        foreach ($admits as $a) {
            $rows[] = [
                $this->fmtDt($a->admitted_at),
                'Bed assigned',
                $this->patientLabel($a->patient),
                'admitted',
            ];
        }

        usort($rows, fn ($a, $b) => strcmp((string) $b[0], (string) $a[0]));

        $lastAt = null;
        if ($requests->first()?->created_at) {
            $lastAt = $requests->first()->created_at;
        }
        if ($admits->first()?->admitted_at && (! $lastAt || $admits->first()->admitted_at->gt($lastAt))) {
            $lastAt = $admits->first()->admitted_at;
        }

        $card =             $this->card(
            'reception',
            'Reception',
            $requestCount + $admitCount,
            $lastAt,
            'blue',
            ['When', 'Action', 'Patient', 'Status'],
            array_slice($rows, 0, 80)
        );
        $card['meta'] = trim(
            ($card['meta'] ? $card['meta'].' · ' : '')
            ."Requests: {$requestCount} · Admitted: {$admitCount}"
        );

        return $card;
    }

    private function careGaps(): array
    {
        $cutoff = now()->subDays(3);
        $activeAdmissionIds = Admission::query()
            ->where('status', 'active')
            ->pluck('id');

        if ($activeAdmissionIds->isEmpty()) {
            return [
                'no_round_3d' => 0,
                'no_psych_upcoming' => 0,
            ];
        }

        $recentRoundAdmissionIds = DoctorRound::query()
            ->whereIn('admission_id', $activeAdmissionIds)
            ->where('round_at', '>=', $cutoff)
            ->pluck('admission_id')
            ->unique();

        $noRound = $activeAdmissionIds->diff($recentRoundAdmissionIds)->count();

        $hasUpcomingPsych = PsychologySession::query()
            ->whereIn('admission_id', $activeAdmissionIds)
            ->whereNotNull('next_session_date')
            ->whereDate('next_session_date', '>=', now()->toDateString())
            ->pluck('admission_id')
            ->unique();

        // Soft signal only: active admissions with no upcoming psych booked (not an error)
        $noPsychUpcoming = max(0, $activeAdmissionIds->count() - $hasUpcomingPsych->count());

        return [
            'no_round_3d' => $noRound,
            'no_psych_upcoming' => $noPsychUpcoming,
        ];
    }

    private function card(
        string $key,
        string $label,
        int $count,
        mixed $lastAt,
        string $tone,
        array $columns,
        array $rows
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'value' => $count,
            'tone' => $tone,
            'meta' => $lastAt ? ('Last: '.$this->fmtDt($lastAt)) : 'No activity',
            'alert' => false,
            'detail' => [
                'title' => $label,
                'columns' => $columns,
                'rows' => $rows,
                'search_placeholder' => 'Search',
            ],
        ];
    }

    private function patientLabel(?Patient $patient): string
    {
        if (! $patient) {
            return '—';
        }
        $name = $patient->full_name ?: 'Patient';
        $code = $patient->patient_code ? " ({$patient->patient_code})" : '';

        return $name.$code;
    }

    private function fmtDt(mixed $value): string
    {
        if (! $value) {
            return '—';
        }
        try {
            return Carbon::parse($value)->timezone(config('app.timezone'))->format('j M Y, g:i a');
        } catch (\Throwable) {
            return (string) $value;
        }
    }
}
