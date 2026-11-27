<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItAssetEntry extends TenantModel
{
    protected function casts(): array
    {
        $m = array_fill_keys(['opening_wdv', 'addition', 'sale_proceeds', 'normal_dep', 'additional_dep', 'additional_carried_forward', 'closing_wdv', 'accumulated_dep'], 'decimal:2');

        return $m + ['put_to_use_date' => 'date', 'half_rate' => 'boolean'];
    }

    public static function searchable(): array { return []; }

    public function asset(): BelongsTo { return $this->belongsTo(Asset::class)->withTrashed(); }
    public function block(): BelongsTo { return $this->belongsTo(ItBlock::class, 'it_block_id')->withTrashed(); }
    public function financialYear(): BelongsTo { return $this->belongsTo(FinancialYear::class)->withTrashed(); }
}
