@php
    $canCompute = auth()->user()->canManageAssets();
    $sum = fn ($k) => array_sum(array_column($blocks, $k));
    $pct = fn ($r) => rtrim(rtrim(number_format((float) $r, 2), '0'), '.').'%';
    $rq = ['fy' => $fy?->id];
@endphp
<x-app-layout title="Income-tax book">
    <x-slot name="header">
        <x-page-header title="Income-tax depreciation" subtitle="Block of assets (s.32 / s.43(6) / s.50) – kept separate from the Companies Act book." icon="layers" :crumbs="['Accounting' => null, 'Income-tax book' => null]">
            @if ($fy)
                <a href="{{ route('reports.show', ['it-depreciation', 'fy' => $fy->id, 'export' => 'xlsx']) }}" class="btn-secondary"><x-icon name="download" class="h-4 w-4"/> 3CD cl. 32 (Excel)</a>
                <a href="{{ route('reports.show', ['it-depreciation', 'fy' => $fy->id, 'export' => 'pdf']) }}" class="btn-secondary"><x-icon name="printer" class="h-4 w-4"/> PDF</a>
            @endif
        </x-page-header>
    </x-slot>

    <div class="card mb-4 flex flex-wrap items-end gap-3 p-4 sm:p-5">
        <form method="GET" class="flex items-end gap-2">
            <div><label class="form-label">Financial year</label><select name="fy" class="form-input" onchange="this.form.submit()">@foreach ($years as $y)<option value="{{ $y->id }}" @selected($fy?->id === $y->id)>{{ $y->name }}</option>@endforeach</select></div>
            <noscript><button class="btn-secondary">Show</button></noscript>
        </form>
        @if ($fy && $canCompute)
            <form method="POST" action="{{ route('it-book.compute') }}">@csrf<input type="hidden" name="fy" value="{{ $fy->id }}">
                <button class="btn-primary"><x-icon name="calculator" class="h-4 w-4"/> {{ $saved ? 'Recompute & save' : 'Compute & save' }}</button></form>
        @endif
        <div class="ml-auto text-[12px] text-ink3">
            @if ($saved)Saved {{ \Illuminate\Support\Carbon::parse($savedAt)->format('d M Y, h:i A') }}@else<span class="font-semibold text-amber-700 dark:text-amber-300">Preview – not saved yet</span>@endif
            @if ($stale) · <span class="font-semibold text-rose-600">register changed since – recompute</span>@endif
        </div>
    </div>
    @foreach ($warnings as $w)<div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">{{ $w }} <a href="{{ route('admin.asset-categories.index') }}" class="font-semibold underline">Categories</a> · <a href="{{ route('admin.it-blocks.index') }}" class="font-semibold underline">IT blocks</a></div>@endforeach

    <div class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <div class="card p-4"><div class="stat-label">Opening WDV</div><div class="stat-value tnum">{{ inr($sum('opening_wdv'), 0) }}</div></div>
        <div class="card p-4"><div class="stat-label">Additions</div><div class="stat-value tnum">{{ inr($sum('additions_full') + $sum('additions_half'), 0) }}</div><div class="text-xs text-ink3">{{ inr($sum('additions_half'), 0) }} used &lt; 180 days</div></div>
        <div class="card p-4 ring-1 ring-brand-200"><div class="stat-label">Depreciation allowable</div><div class="stat-value tnum text-brand-700">{{ inr($sum('total_dep'), 0) }}</div><div class="text-xs text-ink3">incl. additional {{ inr($sum('additional_dep'), 0) }}</div></div>
        <div class="card p-4"><div class="stat-label">Closing WDV</div><div class="stat-value tnum">{{ inr($sum('closing_wdv'), 0) }}</div>@if ($sum('stcg') != 0)<div class="text-xs font-semibold text-rose-600">STCG u/s 50: {{ inr($sum('stcg'), 0) }}</div>@endif</div>
    </div>

    <div class="card mb-6">
        <div class="card-header"><div class="card-title">Block-wise computation {{ $fy?->name }}</div></div>
        <div class="overflow-x-auto">
            <table class="table text-sm">
                <thead><tr><th>Block</th><th class="text-right">Rate</th><th class="text-right">Opening WDV</th><th class="text-right">Additions ≥180 d</th><th class="text-right">Additions &lt;180 d</th><th class="text-right">Sale proceeds</th><th class="text-right">WDV before dep.</th><th class="text-right">Normal dep.</th><th class="text-right">Additional dep.</th><th class="text-right">Closing WDV</th><th class="text-right">STCG u/s 50</th></tr></thead>
                <tbody>
                    @forelse ($blocks as $b)
                        <tr>
                            <td><div class="font-semibold text-ink">{{ $b['name'] }}</div><div class="text-[11.5px] text-ink3">{{ $b['code'] }} · {{ $b['assets'] }} assets @if ($b['additional_brought_forward'] > 0) · b/f addl. {{ inr($b['additional_brought_forward'], 0) }}@endif @if ($b['additional_carried_forward'] > 0) · c/f addl. {{ inr($b['additional_carried_forward'], 0) }}@endif</div>@if ($b['note'])<div class="text-[11.5px] text-amber-700 dark:text-amber-300">{{ $b['note'] }}</div>@endif</td>
                            <td class="text-right tnum">{{ $pct($b['rate']) }}</td>
                            @foreach (['opening_wdv', 'additions_full', 'additions_half', 'sale_proceeds', 'wdv_before_dep', 'normal_dep', 'additional_dep', 'closing_wdv', 'stcg'] as $k)
                                <td class="text-right tnum {{ $k === 'closing_wdv' ? 'font-semibold' : '' }} {{ $k === 'stcg' && $b[$k] != 0 ? 'text-rose-600' : '' }}">{{ $b[$k] != 0 ? inr($b[$k], 0) : '—' }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="11" class="py-10 text-center text-ink3">No IT blocks with assets. Create blocks under Configuration → Income-tax blocks and map them on asset categories.</td></tr>
                    @endforelse
                </tbody>
                @if ($blocks)
                    <tfoot><tr class="font-semibold"><td>Total</td><td></td>@foreach (['opening_wdv', 'additions_full', 'additions_half', 'sale_proceeds', 'wdv_before_dep', 'normal_dep', 'additional_dep', 'closing_wdv', 'stcg'] as $k)<td class="text-right tnum">{{ inr($sum($k), 0) }}</td>@endforeach</tr></tfoot>
                @endif
            </table>
        </div>
    </div>

    @if ($deferred && $deferred['rows'])
        <div class="card mb-6">
            <div class="card-header flex-wrap gap-2">
                <div><div class="card-title">Deferred tax – book WDV vs tax WDV</div><div class="text-xs text-ink3">Companies Act NBV less IT WDV × {{ rtrim(rtrim(number_format($deferred['rate'], 3), '0'), '.') }}%. Positive = deferred tax liability.</div></div>
                <div class="ml-auto flex flex-wrap items-center gap-2">
                    @if (auth()->user()->canManageMasters())
                        <form method="POST" action="{{ route('it-book.settings') }}" class="flex items-center gap-1.5">@csrf @method('PUT')<input type="number" step="0.001" min="0" max="100" name="it_tax_rate" value="{{ (float) $company?->it_tax_rate }}" class="form-input w-24 py-1 text-sm tnum" aria-label="Tax rate %"><button class="btn-secondary py-1 text-xs">Set rate</button></form>
                    @endif
                    <a href="{{ route('reports.show', ['deferred-tax', 'fy' => $fy->id, 'export' => 'xlsx']) }}" class="btn-secondary py-1 text-xs"><x-icon name="download" class="h-3.5 w-3.5"/> Excel</a>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="table text-sm">
                    <thead><tr><th>Block</th><th class="text-right">Book WDV (open)</th><th class="text-right">Tax WDV (open)</th><th class="text-right">DTL / (DTA) open</th><th class="text-right">Book WDV (close)</th><th class="text-right">Tax WDV (close)</th><th class="text-right">Timing diff.</th><th class="text-right">DTL / (DTA) close</th><th class="text-right">P&amp;L charge / (credit)</th></tr></thead>
                    <tbody>
                        @foreach ($deferred['rows'] as $r)
                            <tr><td>{{ $r['block'] }}</td>@foreach (['book_open', 'tax_open', 'dt_open', 'book_close', 'tax_close', 'diff_close', 'dt_close', 'movement'] as $k)<td class="text-right tnum">{{ inr($r[$k], 0) }}</td>@endforeach</tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="font-semibold"><td>Total</td>@foreach (['book_open', 'tax_open', 'dt_open', 'book_close', 'tax_close', 'diff_close', 'dt_close', 'movement'] as $k)<td class="text-right tnum">{{ inr(array_sum(array_column($deferred['rows'], $k)), 0) }}</td>@endforeach</tr></tfoot>
                </table>
            </div>
        </div>
    @endif

    <div class="card">
        <div class="card-header"><div class="card-title">Per-asset IT book {{ $fy?->name }}</div><a href="{{ route('reports.show', ['it-asset-book', 'fy' => $fy?->id, 'export' => 'xlsx']) }}" class="btn-secondary ml-auto py-1 text-xs"><x-icon name="download" class="h-3.5 w-3.5"/> Excel</a></div>
        <div class="hidden overflow-x-auto md:block">
            <table class="table text-sm">
                <thead><tr><th>Asset</th><th class="text-right">Opening WDV</th><th class="text-right">Addition</th><th>Put to use</th><th class="text-right">Sale</th><th class="text-right">Normal</th><th class="text-right">Additional</th><th class="text-right">Closing WDV</th><th class="text-right">IT acc. dep.</th></tr></thead>
                <tbody>
                    @forelse ($assets as $a)
                        <tr>
                            <td><a href="{{ route('assets.show', $a['asset_id']) }}" class="font-mono text-xs font-semibold text-brand-700 hover:underline">{{ $a['asset_code'] }}</a> <span class="text-ink2">{{ \Illuminate\Support\Str::limit($a['name'], 34) }}</span></td>
                            <td class="text-right tnum">{{ inr($a['opening_wdv'], 0) }}</td>
                            <td class="text-right tnum">{{ $a['addition'] ? inr($a['addition'], 0) : '—' }}</td>
                            <td class="whitespace-nowrap text-xs">{{ $a['put_to_use_date'] ? fmt_date($a['put_to_use_date']).($a['half_rate'] ? ' · ½ rate' : '') : '' }}</td>
                            <td class="text-right tnum">{{ $a['sale_proceeds'] ? inr($a['sale_proceeds'], 0) : '—' }}</td>
                            <td class="text-right tnum">{{ inr($a['normal_dep'], 0) }}</td>
                            <td class="text-right tnum">{{ $a['additional_dep'] ? inr($a['additional_dep'], 0) : '—' }}</td>
                            <td class="text-right tnum font-semibold">{{ inr($a['closing_wdv'], 0) }}</td>
                            <td class="text-right tnum">{{ inr($a['accumulated_dep'], 0) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="py-8 text-center text-ink3">No assets in any IT block.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="divide-y divide-line md:hidden">
            @foreach ($assets as $a)
                <a href="{{ route('assets.show', $a['asset_id']) }}" class="flex items-start gap-3 px-4 py-3 text-[13px]">
                    <div class="min-w-0 flex-1"><div class="font-mono text-xs font-semibold text-brand-700">{{ $a['asset_code'] }}</div><div class="truncate text-ink">{{ $a['name'] }}</div><div class="text-[11.5px] text-ink3">Dep. {{ inr($a['normal_dep'] + $a['additional_dep'], 0) }}{{ $a['half_rate'] ? ' · ½ rate' : '' }}</div></div>
                    <div class="text-right tnum font-semibold">{{ inr($a['closing_wdv'], 0) }}</div>
                </a>
            @endforeach
        </div>
        <div class="border-t border-line px-5 py-3 text-[11.5px] text-ink3">Block figures are statutory. Per-asset figures allocate each block's normal depreciation to the assets remaining in it; additional depreciation is asset-specific. The asset register's Companies Act depreciation is not affected.</div>
    </div>
</x-app-layout>
