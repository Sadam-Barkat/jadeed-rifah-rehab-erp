<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffInactivePeriod extends Model
{
    protected $fillable = [
        'user_id',
        'deactivated_at',
        'reactivated_at',
        'reason',
        'deactivated_by',
        'reactivated_by',
    ];

    protected function casts(): array
    {
        return [
            'deactivated_at' => 'datetime',
            'reactivated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
