<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ApprovalRequest extends TenantModel
{
    protected $auditExclude = ['payload'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'rule_snapshot' => 'array', 'amount' => 'decimal:2', 'decided_at' => 'datetime', 'levels_required' => 'integer', 'current_level' => 'integer'];
    }

    public static function searchable(): array { return ['request_number', 'summary']; }

    public function asset(): BelongsTo { return $this->belongsTo(Asset::class)->withTrashed(); }
    public function maker(): BelongsTo { return $this->belongsTo(User::class, 'maker_id')->withTrashed(); }
    public function steps(): HasMany { return $this->hasMany(ApprovalStep::class)->orderBy('id'); }

    public function getActionLabelAttribute(): string
    {
        return ['asset_addition' => 'Asset addition', 'transfer' => 'Transfer', 'disposal' => 'Disposal'][$this->action] ?? $this->action;
    }

    /** Role required at the current level. */
    public function getCurrentRoleAttribute(): ?string
    {
        return $this->rule_snapshot['levels'][$this->current_level - 1] ?? null;
    }

    public function getResultUrlAttribute(): ?string
    {
        return match ($this->result_type) {
            Asset::class => route('assets.show', $this->result_id),
            AssetTransfer::class => route('transfers.show', $this->result_id),
            AssetDisposal::class => route('disposals.show', $this->result_id),
            default => null,
        };
    }
}
