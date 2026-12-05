<?php

namespace App\Support;

use App\Models\Admission;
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

        $blockReason = null;
        if ($invoices->isEmpty()) {
            $blockReason = 'No fee invoice yet. Finance must create the invoice first.';
        } elseif ($pendingPayment) {
            $blockReason = 'A payment is waiting for admin approval.';
        } elseif ($balance > 0.009) {
            $blockReason = 'Fee balance remaining: PKR '.number_format($balance, 0).'. Clear dues before discharge.';
        }

        return [
            'invoice_count' => $invoices->count(),
            'total_fee' => $total,
            'paid_amount' => $paid,
            'balance' => max(0, $balance),
            'pending_payment' => $pendingPayment,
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
