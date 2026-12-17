<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpdSlip extends Model
{
    /** pending → assigned → fee_set → invoiced → paid | void */
    public const STATUSES = ['pending', 'assigned', 'fee_set', 'invoiced', 'paid', 'void'];

    protected $fillable = [
        'slip_code',
        'patient_name',
        'father_name',
        'cnic',
        'phone',
        'notes',
        'status',
        'doctor_user_id',
        'doctor_name',
        'fee_amount',
        'doctor_share',
        'hospital_share',
        'invoice_id',
        'payment_id',
        'created_by',
        'created_at_slip',
        'done_by',
        'done_at',
        'doctor_done_at',
        'invoiced_at',
        'paid_at_opd',
        'printed_at',
        'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'fee_amount' => 'float',
            'doctor_share' => 'float',
            'hospital_share' => 'float',
            'created_at_slip' => 'datetime',
            'done_at' => 'datetime',
            'doctor_done_at' => 'datetime',
            'invoiced_at' => 'datetime',
            'paid_at_opd' => 'datetime',
            'printed_at' => 'datetime',
        ];
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
