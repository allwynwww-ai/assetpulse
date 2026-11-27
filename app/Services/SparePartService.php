<?php

namespace App\Services;

use App\Models\SparePart;
use App\Models\SparePartStock;
use App\Models\StockMovement;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock postings for spare parts. Every posting is one transaction that locks the part and its
 * location stock row, writes a stock-ledger line and updates on-hand. Valuation: moving average
 * cost (receipts re-average; issues, returns, adjustments and transfers move at the current average).
 * Issues to a work order add their value to the WO's parts cost; returns take it back off.
 */
class SparePartService
{
    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function stockRow(SparePart $part, int $locationId): SparePartStock
    {
        $row = SparePartStock::where('spare_part_id', $part->id)->where('location_id', $locationId)->lockForUpdate()->first();

        return $row ?? SparePartStock::create(['spare_part_id' => $part->id, 'location_id' => $locationId, 'quantity' => 0]);
    }

    private function post(SparePart $part, int $locationId, string $type, float $qty, float $unitCost, string $date, array $extra = []): StockMovement
    {
        $row = $this->stockRow($part, $locationId);
        $balance = round((float) $row->quantity + $qty, 3);
        if ($balance < -0.0005) {
            $this->fail('quantity', "Only {$this->qty($row->quantity)} {$part->uom} of {$part->part_code} in stock at this location.");
        }
        $row->quantity = $balance;
        $row->save();

        return StockMovement::create([
            'movement_number' => DocumentNumber::next(StockMovement::class, 'movement_number', 'STK', $date),
            'spare_part_id' => $part->id, 'location_id' => $locationId, 'type' => $type, 'movement_date' => $date,
            'quantity' => round($qty, 3), 'unit_cost' => round($unitCost, 4), 'value' => round($qty * $unitCost, 2),
            'balance_after' => $balance, 'created_by' => Auth::id(),
        ] + $extra);
    }

    private function lockPart(SparePart $part): SparePart
    {
        return SparePart::whereKey($part->id)->lockForUpdate()->firstOrFail();
    }

    private function qty($q): string
    {
        return rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.');
    }

    public function receive(SparePart $part, int $locationId, float $qty, float $unitCost, string $date, array $extra = []): StockMovement
    {
        return DB::transaction(function () use ($part, $locationId, $qty, $unitCost, $date, $extra) {
            $part = $this->lockPart($part);
            $onHand = max(0, (float) $part->stocks()->sum('quantity'));
            $avg = $onHand + $qty > 0 ? ($onHand * (float) $part->unit_cost + $qty * $unitCost) / ($onHand + $qty) : $unitCost;
            $m = $this->post($part, $locationId, 'receipt', $qty, $unitCost, $date, $extra);
            $part->forceFill(['unit_cost' => round($avg, 4)])->save();

            return $m;
        });
    }

    public function issue(SparePart $part, int $locationId, float $qty, string $date, ?WorkOrder $wo, ?string $remarks = null): StockMovement
    {
        return DB::transaction(function () use ($part, $locationId, $qty, $date, $wo, $remarks) {
            $part = $this->lockPart($part);
            if ($wo) {
                $wo = WorkOrder::whereKey($wo->id)->lockForUpdate()->firstOrFail();
                if (in_array($wo->status, ['completed', 'cancelled'], true)) {
                    $this->fail('work_order_id', "{$wo->wo_number} is {$wo->status}; parts can only be issued to open work orders.");
                }
            }
            $m = $this->post($part, $locationId, 'issue', -$qty, (float) $part->unit_cost, $date, ['work_order_id' => $wo?->id, 'remarks' => $remarks]);
            if ($wo) {
                $wo->parts_cost = round((float) $wo->parts_cost + abs((float) $m->value), 2);
                $wo->save();
            }

            return $m;
        });
    }

    /** Return unused parts from a work order (at the cost they were issued at, on average). */
    public function returnFromWorkOrder(SparePart $part, int $locationId, float $qty, string $date, WorkOrder $wo, ?string $remarks = null): StockMovement
    {
        return DB::transaction(function () use ($part, $locationId, $qty, $date, $wo, $remarks) {
            $part = $this->lockPart($part);
            $wo = WorkOrder::whereKey($wo->id)->lockForUpdate()->firstOrFail();
            if (in_array($wo->status, ['completed', 'cancelled'], true)) {
                $this->fail('work_order_id', "{$wo->wo_number} is {$wo->status}.");
            }
            $net = StockMovement::where('work_order_id', $wo->id)->where('spare_part_id', $part->id)->whereIn('type', ['issue', 'return']);
            $issuedQty = -(float) (clone $net)->sum('quantity');
            $issuedVal = -(float) (clone $net)->sum('value');
            if ($qty > $issuedQty + 0.0005) {
                $this->fail('quantity', "Only {$this->qty($issuedQty)} {$part->uom} of {$part->part_code} is issued to {$wo->wo_number}.");
            }
            $unit = $issuedQty > 0 ? $issuedVal / $issuedQty : (float) $part->unit_cost;
            $onHand = max(0, (float) $part->stocks()->sum('quantity'));
            $avg = $onHand + $qty > 0 ? ($onHand * (float) $part->unit_cost + $qty * $unit) / ($onHand + $qty) : $unit;
            $m = $this->post($part, $locationId, 'return', $qty, $unit, $date, ['work_order_id' => $wo->id, 'remarks' => $remarks]);
            $part->forceFill(['unit_cost' => round($avg, 4)])->save();
            $wo->parts_cost = round(max(0, (float) $wo->parts_cost - (float) $m->value), 2);
            $wo->save();

            return $m;
        });
    }

    /** Physical count: set the location's stock to $countedQty (difference posted at average cost). */
    public function adjust(SparePart $part, int $locationId, float $countedQty, string $date, string $reason): ?StockMovement
    {
        return DB::transaction(function () use ($part, $locationId, $countedQty, $date, $reason) {
            $part = $this->lockPart($part);
            $current = (float) $this->stockRow($part, $locationId)->quantity;
            $diff = round($countedQty - $current, 3);
            if (abs($diff) < 0.0005) {
                return null;
            }

            return $this->post($part, $locationId, 'adjustment', $diff, (float) $part->unit_cost, $date, ['remarks' => $reason]);
        });
    }

    public function transfer(SparePart $part, int $fromId, int $toId, float $qty, string $date, ?string $remarks = null): array
    {
        if ($fromId === $toId) {
            $this->fail('to_location_id', 'Choose a different destination location.');
        }

        return DB::transaction(function () use ($part, $fromId, $toId, $qty, $date, $remarks) {
            $part = $this->lockPart($part);
            $out = $this->post($part, $fromId, 'transfer_out', -$qty, (float) $part->unit_cost, $date, ['remarks' => $remarks]);
            $in = $this->post($part, $toId, 'transfer_in', $qty, (float) $part->unit_cost, $date, ['remarks' => $remarks, 'reference' => $out->movement_number]);

            return [$out, $in];
        });
    }
}
