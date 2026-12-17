<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryUsageSlipItem extends Model
{
    protected $fillable = [
        'usage_slip_id',
        'inventory_item_id',
        'quantity',
        'unit',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
        ];
    }

    public function slip(): BelongsTo
    {
        return $this->belongsTo(InventoryUsageSlip::class, 'usage_slip_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
