<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SparePartStock extends TenantModel
{
    protected function casts(): array { return ['quantity' => 'decimal:3']; }

    public static function searchable(): array { return []; }

    public function part(): BelongsTo { return $this->belongsTo(SparePart::class, 'spare_part_id')->withTrashed(); }
    public function location(): BelongsTo { return $this->belongsTo(Location::class)->withTrashed(); }
}
