<?php

namespace App\Support;

use App\Models\CanteenSale;
use App\Models\User;

class StaffCanteenClearance
{
    /**
     * @return array{
     *   canteen_balance: float,
     *   canteen_unpaid_count: int,
     *   canteen_cleared: bool,
     *   block_reason: ?string
     * }
     */
    public static function forUser(User $user): array
    {
        $sales = CanteenSale::query()
            ->where('buyer_type', 'staff')
            ->where('staff_user_id', $user->id)
            ->where('status', '!=', 'void')
            ->where('payment_status', 'unpaid')
            ->orderBy('id')
            ->get(['id', 'total_amount', 'paid_amount']);

        $balance = round((float) $sales->sum(function (CanteenSale $s) {
            return max(0, (float) $s->total_amount - (float) ($s->paid_amount ?: 0));
        }), 2);
        $count = $sales->count();
        $cleared = $balance <= 0.009 && $count === 0;

        return [
            'canteen_balance' => max(0, $balance),
            'canteen_unpaid_count' => $count,
            'canteen_cleared' => $cleared,
            'block_reason' => $cleared
                ? null
                : ('Canteen due: PKR '.number_format(max($balance, 0), 0)
                    .' ('.$count.' unpaid sale'.($count === 1 ? '' : 's')
                    .'). Clear before ending employment.'),
        ];
    }

    public static function assertCleared(User $user): ?string
    {
        $summary = self::forUser($user);

        return $summary['canteen_cleared'] ? null : ($summary['block_reason'] ?? 'Canteen dues are not cleared.');
    }
}
