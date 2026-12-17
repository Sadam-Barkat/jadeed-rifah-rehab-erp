<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatePass extends Model
{
    /** pending = generated · issued = admin done (print ready) · completed = gate photo done */
    public const STATUSES = ['pending', 'issued', 'completed', 'void'];

    public const PERSON_TYPES = ['staff', 'other'];

    protected $fillable = [
        'pass_code',
        'person_type',
        'user_id',
        'person_name',
        'attendance_code',
        'staff_code',
        'role_name',
        'purpose',
        'destination',
        'vehicle_no',
        'notes',
        'status',
        'exit_photo_path',
        'generated_by',
        'generated_at',
        'printed_at',
        'completed_by',
        'completed_at',
        'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'generated_at' => 'datetime',
            'printed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
