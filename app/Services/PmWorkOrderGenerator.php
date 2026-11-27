<?php

namespace App\Services;

use App\Models\PmSchedule;
use App\Models\WorkOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Raises a preventive work order automatically when a PM schedule falls due (current tenant).
 *
 * Due when:
 *  - calendar PMs: next_due_date ≤ today + wo_lead_days
 *  - meter PMs (running hours / shots): units since last service ≥ interval, or the forecast
 *    next_due_date ≤ today + wo_lead_days
 * No duplicates: skipped while the schedule has any open / in-progress / on-hold WO, and a unique
 * index on (company, schedule, pm_due_date) guarantees one WO per occurrence even if two runs race.
 */
class PmWorkOrderGenerator
{
    public function __construct(private MaintenanceService $maintenance) {}

    /** @return array{created:int, skipped:int, work_orders:array} */
    public function run(?Carbon $today = null): array
    {
        $today ??= now()->startOfDay();
        $created = [];
        $skipped = 0;
        $pms = PmSchedule::with(['asset.status'])->where('is_active', true)->where('auto_create_wo', true)->whereHas('asset')->orderBy('id')->get();
        foreach ($pms as $pm) {
            $due = $this->dueDate($pm, $today);
            if (! $due || ! $pm->asset || $pm->asset->isDisposed()) {
                continue;
            }
            $open = WorkOrder::where('pm_schedule_id', $pm->id)->whereIn('status', ['open', 'in_progress', 'on_hold'])->exists();
            $same = WorkOrder::withTrashed()->where('pm_schedule_id', $pm->id)->whereDate('pm_due_date', $due->toDateString())->exists();
            if ($open || $same) {
                $skipped++;

                continue;
            }
            try {
                $wo = DB::transaction(fn () => $this->maintenance->createWorkOrder($pm->asset, [
                    'pm_schedule_id' => $pm->id,
                    'pm_due_date' => $due->toDateString(),
                    'auto_generated' => true,
                    'vendor_id' => $pm->vendor_id,
                    'type' => 'preventive',
                    'priority' => $due->lt($today) ? 'high' : 'medium',
                    'title' => 'PM: '.$pm->title,
                    'description' => trim('Raised automatically from PM schedule '.($pm->code ? $pm->code.' ' : '').'(due '.$due->format('d M Y').").\n".($pm->description ?? '').($pm->checklist ? "\n\nChecklist:\n".$pm->checklist : '')),
                    'reported_date' => $today->toDateString(),
                    'scheduled_date' => $due->lt($today) ? $today->toDateString() : $due->toDateString(),
                    'assigned_to' => $pm->assigned_to,
                ]));
                $created[] = ['id' => $wo->id, 'wo_number' => $wo->wo_number, 'pm' => $pm->title, 'asset' => $pm->asset->asset_code, 'due' => $due->toDateString()];
            } catch (QueryException $e) { // lost a race on the unique index – the other run created it
                Log::info('Auto WO skipped (duplicate)', ['pm' => $pm->id, 'error' => $e->getMessage()]);
                $skipped++;
            }
        }

        return ['created' => count($created), 'skipped' => $skipped, 'work_orders' => $created];
    }

    /** Due date of the occurrence to service, or null when it is not yet time to raise a WO. */
    public function dueDate(PmSchedule $pm, Carbon $today): ?Carbon
    {
        $horizon = $today->copy()->addDays((int) $pm->wo_lead_days);
        if (in_array($pm->frequency_unit, ['running_hours', 'shots'], true)) {
            $since = (float) $pm->meter_current_reading - (float) $pm->meter_last_service_reading;
            if ($pm->meter_current_reading !== null && $since >= (float) $pm->frequency_interval) {
                return $pm->next_due_date && $pm->next_due_date->lte($today) ? $pm->next_due_date->copy() : $today->copy();
            }
        }
        if ($pm->next_due_date && $pm->next_due_date->lte($horizon)) {
            return $pm->next_due_date->copy()->startOfDay();
        }

        return null;
    }
}
