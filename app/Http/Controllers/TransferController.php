<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\AssetTransfer;
use App\Models\CostCenter;
use App\Models\Department;
use App\Models\Location;
use App\Services\TransferService;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

class TransferController extends Controller
{
    public function index(Request $request)
    {
        $transfers = AssetTransfer::with(['asset:id,asset_code,name', 'fromLocation:id,name', 'toLocation:id,name', 'fromDepartment:id,name', 'toDepartment:id,name', 'fromCostCenter:id,code', 'toCostCenter:id,code', 'requestedBy:id,name'])
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w->whereLike('transfer_number', "%{$request->q}%")->orWhereLike('reason', "%{$request->q}%")
                ->orWhereHas('asset', fn ($a) => $a->withTrashed()->whereLike('asset_code', "%{$request->q}%")->orWhereLike('name', "%{$request->q}%"))))
            ->when($request->filled('location'), fn ($q) => $q->where(fn ($w) => $w->where('from_location_id', $request->location)->orWhere('to_location_id', $request->location)))
            ->when($request->filled('from'), fn ($q) => $q->where('transfer_date', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('transfer_date', '<=', $request->to))
            ->orderByDesc('transfer_date')->orderByDesc('id')
            ->paginate(20)->withQueryString();
        $locations = Location::orderBy('name')->pluck('name', 'id');

        return view('transfers.index', compact('transfers', 'locations'));
    }

    public function create(Request $request)
    {
        // Bulk: ?assets[]=1&assets[]=2 – same destination for every selected asset
        $ids = collect((array) $request->query('assets', []))->map(fn ($v) => (int) $v)->filter()->unique()->values();
        if ($ids->count() > 1) {
            $selected = Asset::with(['location:id,name', 'status:id,code'])->whereIn('id', $ids)->orderBy('asset_code')->get();
            abort_if($selected->isEmpty(), 404);
            abort_if($selected->contains(fn ($a) => $a->isDisposed()), 422, 'The selection includes disposed assets, which cannot be transferred.');

            return view('transfers.bulk', $this->lookups() + ['selected' => $selected]);
        }
        if ($ids->count() === 1 && ! $request->filled('asset')) {
            $request->merge(['asset' => $ids->first()]);
        }
        $asset = $request->filled('asset') ? Asset::with(['location', 'department', 'costCenter'])->findOrFail($request->asset) : null;
        abort_if($asset?->isDisposed(), 422, 'This asset has been disposed and cannot be transferred.');

        return view('transfers.create', $this->lookups() + ['asset' => $asset]);
    }

    public function store(Request $request, TransferService $service)
    {
        $cid = Tenant::id();
        $exists = fn ($t) => Rule::exists($t, 'id')->where('company_id', $cid)->whereNull('deleted_at');
        if ($request->has('asset_ids')) {
            return $this->storeBulk($request, $service, $exists);
        }
        $data = $request->validate([
            'asset_id' => ['required', $exists('assets')],
            'transfer_date' => ['required', 'date', 'before_or_equal:today'],
            'to_location_id' => ['required', $exists('locations')],
            'to_department_id' => ['nullable', $exists('departments')],
            'to_cost_center_id' => ['nullable', $exists('cost_centers')],
            'to_custodian' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'affects_depreciation' => ['nullable', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ], [], ['to_location_id' => 'destination location', 'to_department_id' => 'department', 'to_cost_center_id' => 'cost center']);
        $asset = Asset::findOrFail($data['asset_id']);
        $payload = $data + ['affects_depreciation' => $request->boolean('affects_depreciation')];
        if ($req = $this->submitIfNeeded($asset, $payload, $service)) {
            return redirect()->route('approvals.show', $req)->with('success', "Transfer of {$asset->asset_code} sent for approval ({$req->request_number}). The asset moves once it is approved.");
        }
        $t = $service->transfer($asset, $payload);

        return redirect()->route('assets.show', $asset)->with('success', "Transfer {$t->transfer_number} recorded – {$asset->asset_code} moved to {$t->toLocation?->name}.");
    }

    /** All-or-nothing bulk transfer: any failing asset rolls the whole batch back. */
    private function storeBulk(Request $request, TransferService $service, \Closure $exists)
    {
        $data = $request->validate([
            'asset_ids' => ['required', 'array', 'min:1', 'max:200'],
            'asset_ids.*' => ['integer', 'distinct', $exists('assets')],
            'transfer_date' => ['required', 'date', 'before_or_equal:today'],
            'to_location_id' => ['required', $exists('locations')],
            'to_department_id' => ['nullable', $exists('departments')],
            'to_cost_center_id' => ['nullable', $exists('cost_centers')],
            'to_custodian' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'affects_depreciation' => ['nullable', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ], [], ['asset_ids' => 'assets', 'asset_ids.*' => 'asset', 'to_location_id' => 'destination location']);

        $assets = Asset::with('status')->whereIn('id', $data['asset_ids'])->orderBy('asset_code')->get();
        $payload = collect($data)->except('asset_ids')->all() + ['affects_depreciation' => $request->boolean('affects_depreciation')];

        $pending = [];
        $done = DB::transaction(function () use ($assets, $service, $payload, &$pending) {
            $out = [];
            foreach ($assets as $asset) {
                try {
                    if ($req = $this->submitIfNeeded($asset, $payload, $service)) {
                        $pending[] = $req;

                        continue;
                    }
                    $out[] = $service->transfer($asset, $payload);
                } catch (ValidationException $e) {
                    $msgs = collect($e->errors())->flatten()->map(fn ($m) => "{$asset->asset_code}: {$m}")->all();
                    throw ValidationException::withMessages(['asset_ids' => $msgs]);
                }
            }

            return $out;
        });

        if (! $done) {
            return redirect()->route('approvals.index', ['tab' => 'mine'])->with('success', count($pending).' transfer '.str('request')->plural(count($pending)).' sent for approval ('.collect($pending)->pluck('request_number')->implode(', ').').');
        }
        $to = $done[0]->toLocation?->name;
        $extra = $pending ? ' '.count($pending).' more sent for approval ('.collect($pending)->pluck('request_number')->implode(', ').').' : '';

        return redirect()->route('transfers.index')->with('success', count($done).' assets transferred'.($to ? " to {$to}" : '').' ('.$done[0]->transfer_number.' – '.end($done)->transfer_number.').'.$extra);
    }

    /** Above the approval threshold (asset NBV) the transfer becomes a pending request instead. */
    private function submitIfNeeded(Asset $asset, array $payload, TransferService $service): ?\App\Models\ApprovalRequest
    {
        $approvals = app(\App\Services\ApprovalService::class);
        $nbv = (float) $asset->current_book_value;
        if (! $approvals->levels('transfer', $nbv)) {
            return null;
        }
        [, $to] = $service->check($asset, $payload);
        $toLoc = Location::find($to['location_id'])?->name;

        return $approvals->submit('transfer', $nbv, $payload, "Transfer {$asset->asset_code} – {$asset->name}: ".($asset->location?->name ?? '—').' → '.($toLoc ?? '—').' on '.fmt_date($payload['transfer_date']).'. Reason: '.$payload['reason'], $asset);
    }

    public function show(AssetTransfer $transfer)
    {
        $transfer->load(['asset', 'fromLocation', 'toLocation', 'fromDepartment', 'toDepartment', 'fromCostCenter', 'toCostCenter', 'requestedBy', 'auditLogs']);

        return view('transfers.show', compact('transfer'));
    }

    private function lookups(): array
    {
        return [
            'assets' => Asset::whereDoesntHave('disposals', fn ($q) => $q->where('status', 'completed'))->orderBy('asset_code')->get(['id', 'asset_code', 'name', 'location_id', 'department_id', 'cost_center_id', 'custodian']),
            'locations' => Location::orderBy('name')->pluck('name', 'id'),
            'departments' => Department::orderBy('name')->pluck('name', 'id'),
            'costCenters' => CostCenter::orderBy('code')->get()->mapWithKeys(fn ($c) => [$c->id => $c->code.' – '.$c->name]),
        ];
    }
}
