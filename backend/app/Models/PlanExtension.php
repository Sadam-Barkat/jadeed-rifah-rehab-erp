<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlanExtension extends Model
{
    protected $fillable = [
        'extension_code',
        'admission_id',
        'patient_id',
        'fee_package_id',
        'from_program_days',
        'add_program_days',
        'to_program_days',
        'package_name',
        'amount',
        'status',
        'notes',
        'rejection_reason',
        'requested_by',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'from_program_days' => 'integer',
            'add_program_days' => 'integer',
            'to_program_days' => 'integer',
            'amount' => 'float',
            'reviewed_at' => 'datetime',
        ];
    }

    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function feePackage(): BelongsTo
    {
        return $this->belongsTo(FeePackage::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function feePlans(): HasMany
    {
        return $this->hasMany(FeePlan::class);
    }
}
