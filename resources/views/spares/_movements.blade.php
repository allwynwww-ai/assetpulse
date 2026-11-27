@php $q3 = fn ($v) => rtrim(rtrim(number_format((float) $v, 3), '0'), '.'); @endphp
<div class="hidden overflow-x-auto md:block">
    <table class="table text-sm">
        <thead><tr><th>Date</th><th>No.</th>@if ($showPart)<th>Part</th>@endif<th>Type</th><th>Location</th><th class="text-right">Qty</th><th class="text-right">Rate</th><th class="text-right">Value</th><th class="text-right">Balance</th><th>Ref / WO</th></tr></thead>
        <tbody>
            @forelse ($movements as $m)
                <tr>
                    <td class="whitespace-nowrap">{{ fmt_date($m->movement_date) }}</td>
                    <td class="font-mono text-xs">{{ $m->movement_number }}</td>
                    @if ($showPart)<td><a href="{{ route('spare-parts.show', $m->spare_part_id) }}" class="font-mono text-xs font-semibold text-brand-700 hover:underline">{{ $m->part?->part_code }}</a> <span class="text-ink2">{{ \Illuminate\Support\Str::limit($m->part?->name, 30) }}</span></td>@endif
                    <td>{{ \App\Models\StockMovement::TYPES[$m->type] ?? $m->type }}</td>
                    <td class="text-ink2">{{ $m->location?->name }}</td>
                    <td class="text-right tnum font-semibold {{ (float) $m->quantity < 0 ? 'text-rose-600' : 'text-emerald-700 dark:text-emerald-300' }}">{{ (float) $m->quantity > 0 ? '+' : '' }}{{ $q3($m->quantity) }}</td>
                    <td class="text-right tnum">{{ inr($m->unit_cost) }}</td>
                    <td class="text-right tnum">{{ inr($m->value) }}</td>
                    <td class="text-right tnum">{{ $q3($m->balance_after) }}</td>
                    <td class="text-xs">@if ($m->workOrder)<a href="{{ route('work-orders.show', $m->work_order_id) }}" class="font-mono text-brand-700 hover:underline">{{ $m->workOrder->wo_number }}</a>@endif {{ $m->reference }} <span class="text-ink3">{{ $m->remarks }}</span></td>
                </tr>
            @empty
                <tr><td colspan="10" class="py-8 text-center text-ink3">No stock movements.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="divide-y divide-line md:hidden">
    @forelse ($movements as $m)
        <div class="flex items-start gap-3 px-4 py-3 text-[13px]">
            <div class="min-w-0 flex-1">
                <div class="font-semibold text-ink">{{ \App\Models\StockMovement::TYPES[$m->type] ?? $m->type }} @if ($showPart)· {{ $m->part?->part_code }}@endif</div>
                <div class="text-[11.5px] text-ink3">{{ fmt_date($m->movement_date) }} · {{ $m->movement_number }} · {{ $m->location?->name }} {{ $m->workOrder ? '· '.$m->workOrder->wo_number : '' }}</div>
            </div>
            <div class="text-right"><div class="tnum font-semibold {{ (float) $m->quantity < 0 ? 'text-rose-600' : 'text-emerald-700' }}">{{ (float) $m->quantity > 0 ? '+' : '' }}{{ $q3($m->quantity) }}</div><div class="text-[11.5px] text-ink3">{{ inr($m->value, 0) }}</div></div>
        </div>
    @empty
        <div class="px-5 py-8 text-center text-sm text-ink3">No stock movements.</div>
    @endforelse
</div>
