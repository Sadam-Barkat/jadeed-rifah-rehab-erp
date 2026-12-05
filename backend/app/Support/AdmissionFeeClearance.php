<?php

namespace App\Support;

use App\Models\Admission;
use App\Models\CanteenSale;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Support\Collection;

class AdmissionFeeClearance
{
    /**
     * @return array{
     *   invoice_count: int,
     *   total_fee: float,
     *   paid_amount: float,
     *   balance: float,
     *   pending_payment: bool,
     *   plan_cleared: bool,
     *   plan_block_reason: ?string,
     *   canteen_balance: float,
     *   canteen_unpaid_count: int,
     *   canteen_cleared: bool,
     *   canteen_block_reason: ?string,
     *   fee_cleared: bool,
     *   block_reason: ?string,
     *   invoices: list<array<string, mixed>>
     * }
     */
    public static function forAdmission(Admission $admission): array
    {
        /** @var Collection<int, Invoice> $invoices */
        $invoices = Invoice::query()
            ->where('admission_id', $admission->id)
            ->where('status', '!=', 'void')
            ->orderBy('id')
            ->get();

        $total = round((float) $invoices->sum('total_amount'), 2);
        $paid = round((float) $invoices->sum('paid_amount'), 2);
        $balance = round((float) $invoices->sum('balance'), 2);

        $pendingPayment = false;
        if ($invoices->isNotEmpty()) {
            $pendingPayment = Payment::query()
                ->whereIn('invoice_id', $invoices->pluck('id'))
                ->where('approval_status', 'pending')
                ->exists();
        }

        $planBlock = null;
        if ($invoices->isEmpty()) {
            $planBlock = 'No plan fee invoice yet. Finance must create the invoice first.';
        } elseif ($pendingPayment) {
            $planBlock = 'A plan payment is waiting for admin approval.';
        } elseif ($balance > 0.009) {
            $planBlock = 'Plan fee remaining: PKR '.number_format($balance, 0).'.';
        }

        $canteenSales = CanteenSale::query()
            ->where('buyer_type', 'patient')
            ->where('patient_id', $admission->patient_id)
            ->where('status', '!=', 'void')
            ->where('payment_status', 'unpaid')
            ->orderBy('id')
            ->get(['id', 'sale_code', 'total_amount', 'paid_amount', 'payment_status']);

        $canteenBalance = round((float) $canteenSales->sum(function (CanteenSale $s) {
            $due = (float) $s->total_amount - (float) ($s->paid_amount ?: 0);

            return max(0, $due);
        }), 2);
        $canteenCount = $canteenSales->count();

        $canteenBlock = null;
        if ($canteenBalance > 0.009 || $canteenCount > 0) {
            $canteenBlock = 'Canteen due: PKR '.number_format(max($canteenBalance, 0), 0)
                .' ('.$canteenCount.' unpaid sale'.($canteenCount === 1 ? '' : 's').').';
        }

        $reasons = array_values(array_filter([$planBlock, $canteenBlock]));
        $blockReason = $reasons === []
            ? null
            : implode(' ', $reasons).' Clear all dues before discharge.';

        return [
            'invoice_count' => $invoices->count(),
            'total_fee' => $total,
            'paid_amount' => $paid,
            'balance' => max(0, $balance),
            'pending_payment' => $pendingPayment,
            'plan_cleared' => $planBlock === null,
            'plan_block_reason' => $planBlock,
            'canteen_balance' => max(0, $canteenBalance),
            'canteen_unpaid_count' => $canteenCount,
            'canteen_cleared' => $canteenBlock === null,
            'canteen_block_reason' => $canteenBlock,
            'fee_cleared' => $blockReason === null,
            'block_reason' => $blockReason,
            'invoices' => $invoices->map(fn (Invoice $inv) => [
                'id' => $inv->id,
                'invoice_code' => $inv->invoice_code,
                'total_amount' => (float) $inv->total_amount,
                'paid_amount' => (float) $inv->paid_amount,
                'balance' => (float) $inv->balance,
                'status' => $inv->status,
                'due_date' => $inv->due_date?->format('Y-m-d'),
            ])->values()->all(),
        ];
    }

    public static function assertCleared(Admission $admission): ?string
    {
        $summary = self::forAdmission($admission);

        return $summary['fee_cleared'] ? null : ($summary['block_reason'] ?? 'Fees are not cleared.');
    }
}
