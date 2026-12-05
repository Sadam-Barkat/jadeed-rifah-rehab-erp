<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CanteenItem extends Model
{
    public const CATEGORIES = [
        'snacks',
        'drinks',
        'tobacco',
        'meals',
        'other',
    ];

    public const CATEGORY_LABELS = [
        'snacks' => 'Snacks',
        'drinks' => 'Drinks',
        'tobacco' => 'Tobacco',
        'meals' => 'Meals',
        'other' => 'Other',
    ];

    protected $fillable = [
        'item_code',
        'name',
        'category',
        'unit',
        'stock_qty',
        'unit_price',
        'reorder_level',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'stock_qty' => 'float',
            'unit_price' => 'float',
            'reorder_level' => 'integer',
        ];
    }

    public static function categoryLabel(?string $key): string
    {
        $key = $key ?: 'other';

        return self::CATEGORY_LABELS[$key] ?? ucwords(str_replace('_', ' ', $key));
    }

    public static function normalizeCategory(?string $raw): string
    {
        $s = strtolower(trim((string) $raw));
        $s = preg_replace('/[^a-z0-9]+/', '_', $s) ?? '';
        $s = trim($s, '_');

        return $s !== '' ? $s : 'other';
    }

    public function isLowStock(): bool
    {
        return (float) $this->stock_qty <= (float) $this->reorder_level;
    }

    public function stockStatusLabel(): string
    {
        if ((float) $this->stock_qty <= 0) {
            return 'Out of stock';
        }
        if ($this->isLowStock()) {
            return 'Low stock';
        }

        return 'In stock';
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CanteenMovement::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
