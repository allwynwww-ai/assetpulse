<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** Income-tax block of assets (s.2(11)) with its WDV rate. */
class ItBlock extends TenantModel
{
    protected function casts(): array { return ['rate' => 'decimal:2', 'additional_eligible' => 'boolean']; }

    public static function searchable(): array { return ['code', 'name']; }

    public function categories(): HasMany { return $this->hasMany(AssetCategory::class); }
    public function years(): HasMany { return $this->hasMany(ItBlockYear::class); }

    public function label(): string { return $this->name.' @ '.rtrim(rtrim(number_format((float) $this->rate, 2), '0'), '.').'%'; }
}
