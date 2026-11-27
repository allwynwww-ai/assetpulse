<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\SparePart;
use App\Models\StockMovement;
use App\Models\Vendor;
use App\Models\WorkOrder;
use App\Services\SparePartService;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Spare-parts inventory: parts master, stock by location, receipts, issues to work orders, returns, counts, transfers, stock ledger. */
class SparePartController extends Controller
{
    public function __construct(private SparePartService $svc) {}

    public function index(Request $request)
    {
        $parts = SparePart::with('vendor:id,name')->withSum('stocks', 'quantity')
            ->when($request->filled('q'), fn ($q) => $q->search($request->q))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->category))
            ->when(! $request->boolean('inactive'), fn ($q) => $q->where('is_active', true))
            ->orderBy('part_code')->get();
        if ($request->query('stock') === 'low') {
            $parts = $parts->filter(fn ($p) => $p->stockStatus() !== 'ok')->values();
        }
        $low = SparePart::lowStock();

        return view('spares.index', [
            'parts' => $parts, 'low' => $low,
            'categories' => SparePart::whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
            'value' => (float) StockMovement::sum('value'),
        ]);
    }

    public function create()
    {
        return view('spares.form', ['part' => new SparePart(['uom' => 'Nos', 'is_active' => true])] + $this->lookups());
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $opening = $request->validate([
            'opening_qty' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'opening_location_id' => ['nullable', 'required_with:opening_qty', Rule::exists('locations', 'id')->where('company_id', Tenant::id())->whereNull('deleted_at')],
            'opening_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ]);
        $part = SparePart::create($data + ['created_by' => $request->user()->id]);
        if ((float) ($opening['opening_qty'] ?? 0) > 0) {
            $this->svc->receive($part, (int) $opening['opening_location_id'], (float) $opening['opening_qty'], (float) ($opening['opening_cost'] ?? 0), now()->toDateString(), ['reference' => 'Opening stock']);
        }

        return redirect()->route('spare-parts.show', $part)->with('success', "{$part->part_code} added.");
    }

    public function show(SparePart $sparePart)
    {
        $sparePart->loadSum('stocks', 'quantity')->load(['vendor:id,name', 'stocks' => fn ($q) => $q->with('location:id,name,code')->orderBy('location_id')]);

        return view('spares.show', [
            'part' => $sparePart,
            'movements' => $sparePart->movements()->with(['location:id,name', 'workOrder:id,wo_number', 'creator:id,name'])->latest('movement_date')->latest('id')->paginate(25),
            'openWos' => WorkOrder::with('asset:id,asset_code')->whereIn('status', ['open', 'in_progress', 'on_hold'])->orderByDesc('id')->limit(200)->get(['id', 'wo_number', 'title', 'asset_id']),
        ] + $this->lookups());
    }

    public function edit(SparePart $sparePart)
    {
        return view('spares.form', ['part' => $sparePart] + $this->lookups());
    }

    public function update(Request $request, SparePart $sparePart)
    {
        $sparePart->update($this->validated($request, $sparePart));

        return redirect()->route('spare-parts.show', $sparePart)->with('success', 'Part updated.');
    }

    public function ledger(Request $request)
    {
        $q = StockMovement::with(['part:id,part_code,name,uom', 'location:id,name', 'workOrder:id,wo_number', 'creator:id,name'])
            ->when($request->filled('part'), fn ($q) => $q->where('spare_part_id', $request->part))
            ->when($request->filled('location'), fn ($q) => $q->where('location_id', $request->location))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->when($request->filled('from'), fn ($q) => $q->where('movement_date', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('movement_date', '<=', $request->to));
        $totals = (clone $q)->toBase()->selectRaw('COALESCE(SUM(CASE WHEN quantity > 0 THEN value ELSE 0 END),0) inval, COALESCE(SUM(CASE WHEN quantity < 0 THEN -value ELSE 0 END),0) outval')->first();

        return view('spares.ledger', [
            'movements' => $q->latest('movement_date')->latest('id')->paginate(40)->withQueryString(),
            'parts' => SparePart::orderBy('part_code')->get(['id', 'part_code', 'name']), 'totals' => $totals,
        ] + $this->lookups());
    }

    private function loc(): array
    {
        return ['required', Rule::exists('locations', 'id')->where('company_id', Tenant::id())->whereNull('deleted_at')];
    }

    public function receive(Request $request, SparePart $sparePart)
    {
        $d = $request->validate(['location_id' => $this->loc(), 'quantity' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'unit_cost' => ['required', 'numeric', 'min:0', 'max:999999999'], 'movement_date' => ['required', 'date', 'before_or_equal:today'],
            'vendor_id' => ['nullable', Rule::exists('vendors', 'id')->where('company_id', Tenant::id())], 'reference' => ['nullable', 'string', 'max:60'], 'remarks' => ['nullable', 'string', 'max:500']]);
        $m = $this->svc->receive($sparePart, (int) $d['location_id'], (float) $d['quantity'], (float) $d['unit_cost'], $d['movement_date'],
            ['vendor_id' => $d['vendor_id'] ?? $sparePart->vendor_id, 'reference' => $d['reference'] ?? null, 'remarks' => $d['remarks'] ?? null]);

        return back()->with('success', "{$m->movement_number}: received {$this->n($d['quantity'])} {$sparePart->uom}.");
    }

    public function issue(Request $request, SparePart $sparePart)
    {
        $d = $request->validate(['location_id' => $this->loc(), 'quantity' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'movement_date' => ['required', 'date', 'before_or_equal:today'],
            'work_order_id' => ['required', Rule::exists('work_orders', 'id')->where('company_id', Tenant::id())->whereNull('deleted_at')],
            'remarks' => ['nullable', 'string', 'max:500']]);
        $wo = WorkOrder::findOrFail($d['work_order_id']);
        $m = $this->svc->issue($sparePart, (int) $d['location_id'], (float) $d['quantity'], $d['movement_date'], $wo, $d['remarks'] ?? null);

        return back()->with('success', "{$m->movement_number}: issued {$this->n($d['quantity'])} {$sparePart->uom} to {$wo->wo_number} (".inr(abs((float) $m->value)).').');
    }

    public function returnPart(Request $request, SparePart $sparePart)
    {
        $d = $request->validate(['location_id' => $this->loc(), 'quantity' => ['required', 'numeric', 'gt:0'],
            'movement_date' => ['required', 'date', 'before_or_equal:today'],
            'work_order_id' => ['required', Rule::exists('work_orders', 'id')->where('company_id', Tenant::id())->whereNull('deleted_at')],
            'remarks' => ['nullable', 'string', 'max:500']]);
        $wo = WorkOrder::findOrFail($d['work_order_id']);
        $m = $this->svc->returnFromWorkOrder($sparePart, (int) $d['location_id'], (float) $d['quantity'], $d['movement_date'], $wo, $d['remarks'] ?? null);

        return back()->with('success', "{$m->movement_number}: {$this->n($d['quantity'])} {$sparePart->uom} returned from {$wo->wo_number}.");
    }

    public function adjust(Request $request, SparePart $sparePart)
    {
        $d = $request->validate(['location_id' => $this->loc(), 'counted_qty' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'movement_date' => ['required', 'date', 'before_or_equal:today'], 'remarks' => ['required', 'string', 'min:3', 'max:500']]);
        $m = $this->svc->adjust($sparePart, (int) $d['location_id'], (float) $d['counted_qty'], $d['movement_date'], $d['remarks']);

        return back()->with('success', $m ? "{$m->movement_number}: stock adjusted by {$this->n($m->quantity)} {$sparePart->uom}." : 'Count matches the book stock – nothing posted.');
    }

    public function transfer(Request $request, SparePart $sparePart)
    {
        $d = $request->validate(['location_id' => $this->loc(), 'to_location_id' => $this->loc(), 'quantity' => ['required', 'numeric', 'gt:0'],
            'movement_date' => ['required', 'date', 'before_or_equal:today'], 'remarks' => ['nullable', 'string', 'max:500']]);
        [$out] = $this->svc->transfer($sparePart, (int) $d['location_id'], (int) $d['to_location_id'], (float) $d['quantity'], $d['movement_date'], $d['remarks'] ?? null);

        return back()->with('success', "{$out->movement_number}: {$this->n($d['quantity'])} {$sparePart->uom} transferred.");
    }

    private function n($q): string
    {
        return rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.');
    }

    private function validated(Request $request, ?SparePart $part = null): array
    {
        $cid = Tenant::id();
        $d = $request->validate([
            'part_code' => ['required', 'string', 'max:40', Rule::unique('spare_parts', 'part_code')->where('company_id', $cid)->ignore($part?->id)],
            'name' => ['required', 'string', 'max:255'], 'category' => ['nullable', 'string', 'max:60'], 'make_model' => ['nullable', 'string', 'max:255'],
            'uom' => ['required', 'string', 'max:20'], 'min_level' => ['nullable', 'numeric', 'min:0'], 'reorder_level' => ['nullable', 'numeric', 'min:0', 'gte:min_level'],
            'reorder_qty' => ['nullable', 'numeric', 'min:0'], 'vendor_id' => ['nullable', Rule::exists('vendors', 'id')->where('company_id', $cid)->whereNull('deleted_at')],
            'bin_location' => ['nullable', 'string', 'max:60'], 'notes' => ['nullable', 'string', 'max:2000'], 'is_active' => ['boolean'],
        ], ['reorder_level.gte' => 'The reorder level must be at least the minimum level.']);
        $d['min_level'] = (float) ($d['min_level'] ?? 0);
        $d['reorder_level'] = (float) ($d['reorder_level'] ?? 0);
        $d['is_active'] = $request->boolean('is_active');

        return $d;
    }

    private function lookups(): array
    {
        return ['locations' => Location::orderBy('name')->pluck('name', 'id'), 'vendors' => Vendor::orderBy('name')->pluck('name', 'id')];
    }
}
