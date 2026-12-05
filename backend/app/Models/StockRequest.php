<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockRequest extends Model
{
    public const DEPARTMENTS = ['pharmacy', 'inventory', 'kitchen', 'canteen'];

    public const STATUSES = [
        'draft',
        'pending_purchase',
        'awaiting_bill',
        'pending_bill',
        'completed',
        'rejected',
    ];

    protected $fillable = [
        'request_code',
        'department',
        'status',
        'estimated_total',
        'final_total',
        'requested_by',
        'purchase_approved_by',
        'purchase_approved_at',
        'bill_confirmed_by',
        'bill_confirmed_at',
        'bill_image_path',
        'notes',
        'rejection_reason',
        'rejected_by',
        'rejected_at',
        'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'estimated_total' => 'float',
            'final_total' => 'float',
            'purchase_approved_at' => 'datetime',
            'bill_confirmed_at' => 'datetime',
            'rejected_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockRequestItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function purchaseApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'purchase_approved_by');
    }

    public function billConfirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bill_confirmed_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function isEditable(): bool
    {
        return $this->status === 'draft';
    }

    public static function departmentLabel(string $department): string
    {
        return match ($department) {
            'pharmacy' => 'Pharmacy',
            'inventory' => 'Inventory',
            'kitchen' => 'Kitchen',
            'canteen' => 'Canteen',
            default => ucfirst($department),
        };
    }
}
