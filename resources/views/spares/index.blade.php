@php $canWrite = auth()->user()->canManageAssets(); $q3 = fn ($v) => rtrim(rtrim(number_format((float) $v, 3), '0'), '.'); @endphp
<x-app-layout title="Spare parts">
    <x-slot name="header">
        <x-page-header title="Spare parts" subtitle="Stores inventory for maintenance – stock by location, reorder levels and issues to work orders." icon="package" :crumbs="['Operations' => null, 'Spare parts' => null]">
            <a href="{{ route('spare-parts.ledger') }}" class="btn-secondary"><x-icon name="list" class="h-4 w-4"/> Stock ledger</a>
            @if ($canWrite)<a href="{{ route('spare-parts.create') }}" class="btn-primary"><x-icon name="plus" class="h-4 w-4"/> Add part</a>@endif
        </x-page-header>
    </x-slot>

    <div class="mb-4 grid gap-3 sm:grid-cols-3">
        <div class="card p-4"><div class="stat-label">Parts</div><div class="stat-value">{{ $parts->count() }}</div></div>
        <div class="card p-4"><div class="stat-label">Stock value (moving average)</div><div class="stat-value tnum">{{ inr($value, 0) }}</div></div>
        <a href="{{ route('spare-parts.index', ['stock' => 'low']) }}" class="card p-4 {{ $low->count() ? 'ring-1 ring-rose-200 dark:ring-rose-500/30' : '' }}"><div class="stat-label">At / below reorder level</div><div class="stat-value {{ $low->count() ? 'text-rose-600' : '' }}">{{ $low->count() }}</div></a>
    </div>

    <div class="card">
        <form method="GET" class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3 sm:px-5">
            <input type="search" name="q" value="{{ request('q') }}" placeholder="Part code, name, make" class="form-input w-full py-1.5 text-sm sm:w-60">
            <select name="category" class="form-input w-auto py-1.5 text-sm"><option value="">All categories</option>@foreach ($categories as $c)<option @selected(request('category') === $c)>{{ $c }}</option>@endforeach</select>
            <select name="stock" class="form-input w-auto py-1.5 text-sm"><option value="">All stock</option><option value="low" @selected(request('stock') === 'low')>Low stock only</option></select>
            <button class="btn-primary py-1.5">Filter</button>
        </form>
        <div class="hidden overflow-x-auto md:block">
            <table class="table">
                <thead><tr><th>Part</th><th>Category</th><th class="text-right">On hand</th><th class="text-right">Min / reorder</th><th class="text-right">Avg cost</th><th class="text-right">Value</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($parts as $p)
                        @php $oh = $p->onHand(); @endphp
                        <tr>
                            <td><a href="{{ route('spare-parts.show', $p) }}" class="font-mono text-xs font-semibold text-brand-700 hover:underline">{{ $p->part_code }}</a><div class="text-[13px] text-ink">{{ $p->name }}</div></td>
                            <td class="text-sm text-ink2">{{ $p->category ?? '—' }}</td>
                            <td class="text-right tnum font-semibold">{{ $q3($oh) }} <span class="text-xs font-normal text-ink3">{{ $p->uom }}</span></td>
                            <td class="text-right tnum text-sm text-ink2">{{ $q3($p->min_level) }} / {{ $q3($p->reorder_level) }}</td>
                            <td class="text-right tnum text-sm">{{ inr($p->unit_cost) }}</td>
                            <td class="text-right tnum text-sm">{{ inr($oh * (float) $p->unit_cost, 0) }}</td>
                            <td>@include('spares._status', ['status' => $p->stockStatus($oh)])</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-sm text-ink3">No spare parts yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="divide-y divide-line md:hidden">
            @forelse ($parts as $p)
                @php $oh = $p->onHand(); @endphp
                <a href="{{ route('spare-parts.show', $p) }}" class="flex items-start gap-3 px-4 py-3">
                    <div class="min-w-0 flex-1"><div class="font-mono text-xs font-semibold text-brand-700">{{ $p->part_code }}</div><div class="text-[13px] text-ink">{{ $p->name }}</div><div class="mt-1">@include('spares._status', ['status' => $p->stockStatus($oh)])</div></div>
                    <div class="text-right"><div class="font-semibold tnum">{{ $q3($oh) }} {{ $p->uom }}</div><div class="text-[11.5px] text-ink3">reorder {{ $q3($p->reorder_level) }}</div></div>
                </a>
            @empty
                <div class="px-5 py-10 text-center text-sm text-ink3">No spare parts yet.</div>
            @endforelse
        </div>
    </div>
</x-app-layout>
