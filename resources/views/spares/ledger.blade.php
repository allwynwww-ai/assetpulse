<x-app-layout title="Stock ledger">
    <x-slot name="header">
        <x-page-header title="Stock ledger" subtitle="Every receipt, issue, return, count and transfer, valued at moving average cost." icon="list" :crumbs="['Spare parts' => route('spare-parts.index'), 'Stock ledger' => null]"/>
    </x-slot>
    <div class="card">
        <form method="GET" class="flex flex-wrap items-end gap-2 border-b border-line px-4 py-3 sm:px-5">
            <select name="part" class="form-input w-full py-1.5 text-sm sm:w-56"><option value="">All parts</option>@foreach ($parts as $p)<option value="{{ $p->id }}" @selected(request('part') == $p->id)>{{ $p->part_code }} – {{ \Illuminate\Support\Str::limit($p->name, 30) }}</option>@endforeach</select>
            <select name="location" class="form-input w-auto py-1.5 text-sm"><option value="">All locations</option>@foreach ($locations as $id => $n)<option value="{{ $id }}" @selected(request('location') == $id)>{{ $n }}</option>@endforeach</select>
            <select name="type" class="form-input w-auto py-1.5 text-sm"><option value="">All types</option>@foreach (\App\Models\StockMovement::TYPES as $k => $l)<option value="{{ $k }}" @selected(request('type') === $k)>{{ $l }}</option>@endforeach</select>
            <input type="date" name="from" value="{{ request('from') }}" class="form-input w-auto py-1.5 text-sm" aria-label="From">
            <input type="date" name="to" value="{{ request('to') }}" class="form-input w-auto py-1.5 text-sm" aria-label="To">
            <button class="btn-primary py-1.5">Filter</button>
            <span class="ml-auto text-[12px] text-ink3">In {{ inr($totals->inval ?? 0, 0) }} · Out {{ inr($totals->outval ?? 0, 0) }}</span>
        </form>
        @include('spares._movements', ['showPart' => true])
        @if ($movements->hasPages())<div class="border-t border-line px-5 py-3">{{ $movements->links() }}</div>@endif
    </div>
</x-app-layout>
