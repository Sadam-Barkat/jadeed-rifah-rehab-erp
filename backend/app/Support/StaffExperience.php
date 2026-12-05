<?php

namespace App\Support;

use App\Models\StaffInactivePeriod;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class StaffExperience
{
    /**
     * Active service months = calendar span from join → asOf, minus inactive gaps.
     *
     * @param  Collection<int, StaffInactivePeriod>|null  $periods
     * @return array{months: int, label: string, inactive_days: int, service_end: ?string, service_end_label: ?string}
     */
    public static function for(User $user, ?Collection $periods = null, ?Carbon $asOf = null): array
    {
        $asOf = $asOf?->copy() ?? now();
        $joinedRaw = $user->joined_on ?: $user->created_at;
        if (! $joinedRaw) {
            return [
                'months' => 0,
                'label' => '—',
                'inactive_days' => 0,
                'service_end' => null,
                'service_end_label' => null,
            ];
        }

        $joined = Carbon::parse($joinedRaw)->startOfDay();
        $periods = $periods ?? $user->inactivePeriods()->orderBy('deactivated_at')->get();

        $open = $periods->first(fn (StaffInactivePeriod $p) => $p->reactivated_at === null);
        // Certificate / "to date" end: last day of active service when currently inactive
        $serviceEnd = $user->is_active
            ? null
            : ($open?->deactivated_at?->copy()
                ?? $user->updated_at?->copy()
                ?? $asOf->copy());

        $spanEnd = $user->is_active ? $asOf->copy() : ($serviceEnd?->copy() ?? $asOf->copy());
        if ($spanEnd->lt($joined)) {
            $spanEnd = $joined->copy();
        }

        $inactiveDays = 0;
        foreach ($periods as $period) {
            $start = Carbon::parse($period->deactivated_at)->startOfDay();
            if ($start->gt($spanEnd)) {
                continue;
            }
            $end = $period->reactivated_at
                ? Carbon::parse($period->reactivated_at)->startOfDay()
                : $spanEnd->copy();
            if ($end->lt($start)) {
                continue;
            }
            // Open period while inactive: already excluded because spanEnd = deactivated_at
            if ($period->reactivated_at === null && ! $user->is_active) {
                continue;
            }
            if ($end->gt($spanEnd)) {
                $end = $spanEnd->copy();
            }
            if ($start->lt($joined)) {
                $start = $joined->copy();
            }
            $inactiveDays += max(0, $start->diffInDays($end));
        }

        $grossDays = max(0, $joined->diffInDays($spanEnd));
        $activeDays = max(0, $grossDays - $inactiveDays);
        $months = (int) floor($activeDays / 30);

        return [
            'months' => $months,
            'label' => self::labelFromMonths($months, $activeDays),
            'inactive_days' => $inactiveDays,
            'service_end' => $serviceEnd?->toDateString(),
            'service_end_label' => $serviceEnd?->format('d M Y'),
        ];
    }

    public static function labelFromMonths(int $months, int $activeDays = 0): string
    {
        if ($months < 1) {
            return $activeDays > 0 ? 'Less than 1 month' : '—';
        }
        $years = intdiv($months, 12);
        $rem = $months % 12;
        if ($years === 0) {
            return $rem.' month'.($rem === 1 ? '' : 's');
        }
        if ($rem === 0) {
            return $years.' year'.($years === 1 ? '' : 's');
        }

        return $years.' year'.($years === 1 ? '' : 's').' '.$rem.' month'.($rem === 1 ? '' : 's');
    }
}
