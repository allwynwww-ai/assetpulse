<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\PmSchedule;
use App\Models\Vendor;
use App\Services\MaintenanceService;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PmScheduleController extends Controller
{
    public function index(Request $request)
    {
        $view = $request->input('view', 'all');
        $today = now()->toDateString();
        $q = PmSchedule::with(['asset:id,asset_code,name,location_id', 'asset.location:id,name', 'vendor:id,name'])
            ->whereHas('asset')
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w->whereLike('title', "%{$request->q}%")->orWhereLike('code', "%{$request->q}%")
                ->orWhereHas('asset', fn ($a) => $a->whereLike('asset_code', "%{$request->q}%")->orWhereLike('name', "%{$request->q}%"))));
        match ($view) {
            'overdue' => $q->where('is_active', true)->where('next_due_date', '<', $today),
            'due30' => $q->where('is_active', true)->whereBetween('next_due_date', [$today, now()->addDays(30)->toDateString()]),
            'inactive' => $q->where('is_active', false),
            default => $q->where('is_active', true),
        };
        $schedules = $q->orderByRaw('next_due_date IS NULL')->orderBy('next_due_date')->paginate(25)->withQueryString();
        $counts = [
            'overdue' => PmSchedule::whereHas('asset')->where('is_active', true)->where('next_due_date', '<', $today)->count(),
            'due30' => PmSchedule::whereHas('asset')->where('is_active', true)->whereBetween('next_due_date', [$today, now()->addDays(30)->toDateString()])->count(),
            'all' => PmSchedule::whereHas('asset')->where('is_active', true)->count(),
        ];

        return view('maintenance.pm-index', compact('schedules', 'counts', 'view'));
    }

    public function create(Request $request)
    {
        $pm = new PmSchedule(['frequency_unit' => 'months', 'frequency_interval' => 1, 'alert_days_before' => 7, 'auto_create_wo' => true, 'wo_lead_days' => 3, 'start_date' => now(), 'asset_id' => $request->asset, 'is_active' => true]);

        return view('maintenance.pm-form', $this->lookups() + ['pm' => $pm]);
    }

    public function store(Request $request, MaintenanceService $svc)
    {
        $pm = new PmSchedule($this->validated($request));
        $this->guardAsset($pm->asset_id);
        $pm->next_due_date = $request->filled('next_due_date') ? $request->next_due_date : $svc->nextDue($pm)?->toDateString();
        $pm->save();

        return redirect()->route('pm-schedules.index')->with('success', "PM schedule “{$pm->title}” created – next due ".fmt_date($pm->next_due_date).'.');
    }

    public function edit(PmSchedule $pmSchedule)
    {
        return view('maintenance.pm-form', $this->lookups() + ['pm' => $pmSchedule]);
    }

    public function update(Request $request, PmSchedule $pmSchedule, MaintenanceService $svc)
    {
        $pmSchedule->fill($this->validated($request));
        if ($request->filled('next_due_date') && $request->next_due_date !== optional($pmSchedule->getOriginal('next_due_date'))->toDateString()) {
            $pmSchedule->next_due_date = $request->next_due_date;
        } else {
            $svc->refreshNextDue($pmSchedule);
        }
        $pmSchedule->save();

        return redirect()->route('pm-schedules.index')->with('success', "PM schedule updated – next due ".fmt_date($pmSchedule->next_due_date).'.');
    }

    public function destroy(PmSchedule $pmSchedule)
    {
        $pmSchedule->delete();

        return back()->with('success', 'PM schedule removed.');
    }

    private function validated(Request $request): array
    {
        $cid = Tenant::id();
        $data = $request->validate([
            'asset_id' => ['required', Rule::exists('assets', 'id')->where('company_id', $cid)->whereNull('deleted_at')],
            'vendor_id' => ['nullable', Rule::exists('vendors', 'id')->where('company_id', $cid)->whereNull('deleted_at')],
            'code' => ['nullable', 'string', 'max:30'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'frequency_unit' => ['required', Rule::in(array_keys(PmSchedule::FREQUENCY_UNITS))],
            'frequency_interval' => ['required', 'integer', 'min:1', 'max:1000000'],
            'start_date' => ['required', 'date'],
            'last_done_date' => ['nullable', 'date', 'before_or_equal:today'],
            'next_due_date' => ['nullable', 'date'],
            'meter_last_service_reading' => ['nullable', 'numeric', 'min:0', 'required_if:frequency_unit,running_hours,shots'],
            'meter_current_reading' => ['nullable', 'numeric', 'gte:meter_last_service_reading', 'required_if:frequency_unit,running_hours,shots'],
            'meter_daily_average' => ['nullable', 'numeric', 'min:0', 'required_if:frequency_unit,running_hours,shots'],
            'alert_days_before' => ['required', 'integer', 'min:0', 'max:365'],
            'estimated_cost' => ['nullable', 'numeric', 'min:0'],
            'estimated_hours' => ['nullable', 'numeric', 'min:0'],
            'assigned_to' => ['nullable', 'string', 'max:255'],
            'checklist' => ['nullable', 'string', 'max:4000'],
            'wo_lead_days' => ['nullable', 'integer', 'min:0', 'max:90'],
        ], ['meter_current_reading.gte' => 'Current reading cannot be lower than the reading at last service.']);
        $data['is_active'] = $request->boolean('is_active');
        $data['auto_create_wo'] = $request->boolean('auto_create_wo');
        $data['wo_lead_days'] = (int) ($data['wo_lead_days'] ?? 3);
        $data['estimated_cost'] ??= 0;
        unset($data['next_due_date']);

        return $data;
    }

    private function guardAsset($id): void
    {
        $a = Asset::find($id);
        abort_if(! $a || $a->isDisposed(), 422, 'PM cannot be scheduled for a disposed asset.');
    }

    private function lookups(): array
    {
        return [
            'assets' => Asset::whereHas('status', fn ($q) => $q->whereNotIn('code', ['DISPOSED', 'SCRAPPED']))->orderBy('asset_code')->get(['id', 'asset_code', 'name']),
            'vendors' => Vendor::orderBy('name')->pluck('name', 'id'),
        ];
    }

    /** Raise work orders for every PM that has fallen due (same logic as the daily job). */
    public function generate(\App\Services\PmWorkOrderGenerator $gen)
    {
        $res = $gen->run();

        return redirect()->route('work-orders.index', ['auto' => 1])->with('success', $res['created']
            ? $res['created'].' work '.str('order')->plural($res['created']).' raised from due PM schedules ('.collect($res['work_orders'])->pluck('wo_number')->implode(', ').').'
            : 'No PM schedules are due for a new work order.');
    }
}
