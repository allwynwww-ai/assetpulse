<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SparePart extends TenantModel
{
    protected function casts(): array
    {
        return ['unit_cost' => 'decimal:4', 'min_level' => 'decimal:3', 'reorder_level' => 'decimal:3', 'reorder_qty' => 'decimal:3', 'is_active' => 'boolean'];
    }

    public static function searchable(): array { return ['part_code', 'name', 'category', 'make_model']; }

    public function vendor(): BelongsTo { return $this->belongsTo(Vendor::class)->withTrashed(); }
    public function stocks(): HasMany { return $this->hasMany(SparePartStock::class); }
    public function movements(): HasMany { return $this->hasMany(StockMovement::class); }

    /** On-hand across all locations (uses the withSum alias when loaded). */
    public function onHand(): float
    {
        return round((float) ($this->stocks_sum_quantity ?? $this->stocks()->sum('quantity')), 3);
    }

    /** out | below_min | reorder | ok */
    public function stockStatus(?float $qty = null): string
    {
        $qty ??= $this->onHand();
        if ($qty <= 0 && ((float) $this->reorder_level > 0 || (float) $this->min_level > 0)) {
            return 'out';
        }
        if ((float) $this->min_level > 0 && $qty <= (float) $this->min_level) {
            return 'below_min';
        }
        if ((float) $this->reorder_level > 0 && $qty <= (float) $this->reorder_level) {
            return 'reorder';
        }

        return 'ok';
    }

    public const STATUS = [
        'out' => ['Out of stock', 'rose'], 'below_min' => ['Below minimum', 'rose'],
        'reorder' => ['Reorder', 'amber'], 'ok' => ['In stock', 'emerald'],
    ];

    /** Parts at or below their reorder (or minimum) level. */
    public static function lowStockQuery()
    {
        return static::query()->where('is_active', true)->withSum('stocks', 'quantity')
            ->where(fn ($q) => $q->where('reorder_level', '>', 0)->orWhere('min_level', '>', 0));
    }

    public static function lowStock()
    {
        return static::lowStockQuery()->orderBy('part_code')->get()->filter(fn ($p) => $p->stockStatus() !== 'ok')->values();
    }
}
