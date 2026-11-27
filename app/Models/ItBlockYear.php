<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItBlockYear extends TenantModel
{
    protected function casts(): array
    {
        $m = array_fill_keys(['opening_wdv', 'additions_full', 'additions_half', 'sale_proceeds', 'wdv_before_dep', 'normal_dep', 'additional_dep',
            'additional_brought_forward', 'additional_carried_forward', 'total_dep', 'closing_wdv', 'stcg'], 'decimal:2');

        return $m + ['rate' => 'decimal:2', 'details' => 'array', 'computed_at' => 'datetime'];
    }

    public static function searchable(): array { return []; }

    public function block(): BelongsTo { return $this->belongsTo(ItBlock::class, 'it_block_id')->withTrashed(); }
    public function financialYear(): BelongsTo { return $this->belongsTo(FinancialYear::class)->withTrashed(); }
}
