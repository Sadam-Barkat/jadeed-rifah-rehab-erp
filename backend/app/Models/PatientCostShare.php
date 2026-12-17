<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientCostShare extends Model
{
    public const KIND_COOK_USE = 'cook_use';

    protected $fillable = [
        'patient_id',
        'kind',
        'amount',
        'source_type',
        'source_id',
        'source_code',
        'active_patient_count',
        'source_total',
        'occurred_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'source_total' => 'float',
            'active_patient_count' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
