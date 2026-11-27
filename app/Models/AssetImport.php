<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetImport extends TenantModel
{
    /** Never copy the bulky row payload into the audit trail. */
    protected $auditExclude = ['rows'];

    protected function casts(): array
    {
        return ['rows' => 'array', 'committed_at' => 'datetime', 'total_cost' => 'decimal:2', 'total_opening_acc' => 'decimal:2'];
    }

    public static function searchable(): array { return ['filename']; }

    public function user(): BelongsTo { return $this->belongsTo(User::class)->withTrashed(); }

    public function auditLabel(): string
    {
        return 'Import #'.$this->getKey().' '.$this->filename;
    }
}
