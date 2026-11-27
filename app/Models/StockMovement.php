<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends TenantModel
{
    public const TYPES = [
        'receipt' => 'Receipt', 'issue' => 'Issue to WO', 'return' => 'Return from WO',
        'adjustment' => 'Adjustment', 'transfer_out' => 'Transfer out', 'transfer_in' => 'Transfer in',
    ];

    protected function casts(): array
    {
        return ['movement_date' => 'date', 'quantity' => 'decimal:3', 'unit_cost' => 'decimal:4', 'value' => 'decimal:2', 'balance_after' => 'decimal:3'];
    }

    public static function searchable(): array { return ['movement_number', 'reference', 'remarks']; }

    public function part(): BelongsTo { return $this->belongsTo(SparePart::class, 'spare_part_id')->withTrashed(); }
    public function location(): BelongsTo { return $this->belongsTo(Location::class)->withTrashed(); }
    public function workOrder(): BelongsTo { return $this->belongsTo(WorkOrder::class)->withTrashed(); }
    public function vendor(): BelongsTo { return $this->belongsTo(Vendor::class)->withTrashed(); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by')->withTrashed(); }
}
