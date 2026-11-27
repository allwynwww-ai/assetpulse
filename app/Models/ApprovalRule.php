<?php

namespace App\Models;

class ApprovalRule extends TenantModel
{
    public const ACTIONS = [
        'asset_addition' => ['Asset additions', 'Original cost of the new asset'],
        'transfer' => ['Transfers', 'Net book value of the asset being moved'],
        'disposal' => ['Disposals', 'Net book value at the disposal date'],
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'min_amount' => 'decimal:2', 'level2_min_amount' => 'decimal:2'];
    }

    public function auditLabel(): string
    {
        return 'Approval rule: '.(self::ACTIONS[$this->action][0] ?? $this->action);
    }

    /** Levels that apply to an amount: [] (no approval) or ['company_admin'] or ['asset_manager', 'company_admin']. */
    public function levelsFor(float $amount): array
    {
        if (! $this->is_active || $amount < (float) $this->min_amount) {
            return [];
        }
        $levels = [$this->level1_role];
        if ($this->level2_role && ($this->level2_min_amount === null || $amount >= (float) $this->level2_min_amount)) {
            $levels[] = $this->level2_role;
        }

        return $levels;
    }
}
