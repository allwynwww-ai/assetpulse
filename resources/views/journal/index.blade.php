@php
    $q = ['from' => $from, 'to' => $to, 'sources' => $sources];
    $srcIcon = ['depreciation' => 'calculator', 'disposal' => 'archive', 'addition' => 'plus'];
@endphp
<x-app-layout title="Journal export">
    <x-slot name="header">
        <x-page-header title="Journal export" subtitle="Depreciation, disposal and capitalisation journals for Tally (XML) or any ledger (CSV)." icon="download" :crumbs="['Accounting' => null, 'Journal export' => null]">
            @if (auth()->user()->canManageMasters())<a href="{{ route('journal.ledgers') }}" class="btn-secondary"><x-icon name="sliders" class="h-4 w-4"/> Ledger mapping</a>@endif
        </x-page-header>
    </x-slot>

    <form method="GET" class="card mb-4 grid gap-4 p-4 sm:grid-cols-2 lg:grid-cols-[auto_auto_1fr_auto] lg:items-end sm:p-5">
        <div><label class="form-label">From</label><input type="date" name="from" value="{{ $from }}" class="form-input" required></div>
        <div><label class="form-label">To</label><input type="date" name="to" value="{{ $to }}" class="form-input" required></div>
        <div class="sm:col-span-2 lg:col-span-1"><span class="form-label">Include</span>
            <div class="flex flex-wrap gap-x-4 gap-y-2 pt-1">
                @foreach (\App\Services\Accounting\JournalExporter::SOURCES as $k => $l)
                    <label class="flex items-center gap-2 text-[13px]"><input type="checkbox" name="sources[]" value="{{ $k }}" @checked(in_array($k, $sources)) class="rounded border-slate-300 text-brand-600"> {{ $l }}</label>
                @endforeach
            </div>
        </div>
        <button class="btn-primary"><x-icon name="search" class="h-4 w-4"/> Preview</button>
    </form>
    @error('to')<div class="mb-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-2 text-sm text-rose-700">{{ $message }}</div>@enderror

    <div class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <div class="card p-4"><div class="stat-label">Vouchers</div><div class="stat-value">{{ $vouchers->count() }}</div></div>
        <div class="card p-4"><div class="stat-label">Total debit = credit</div><div class="stat-value tnum">{{ inr($totals['debit']) }}</div>
            <div class="mt-1 text-xs {{ $totals['unbalanced'] ? 'text-rose-600' : 'text-emerald-600' }}">{{ $totals['unbalanced'] ? $totals['unbalanced'].' unbalanced voucher(s)' : 'All vouchers balance' }}</div></div>
        <div class="card p-4 sm:col-span-2">
            <div class="stat-label">Download</div>
            <div class="mt-2 flex flex-wrap gap-2">
                <a href="{{ route('journal.download', ['xml'] + $q) }}" class="btn-primary {{ $vouchers->isEmpty() ? 'pointer-events-none opacity-50' : '' }}"><x-icon name="download" class="h-4 w-4"/> Tally XML</a>
                <a href="{{ route('journal.download', ['csv'] + $q) }}" class="btn-secondary {{ $vouchers->isEmpty() ? 'pointer-events-none opacity-50' : '' }}"><x-icon name="download" class="h-4 w-4"/> CSV</a>
            </div>
            <div class="mt-2 text-[11.5px] text-ink3">TallyPrime: Gateway → Import → Transactions → choose the XML. Voucher type “{{ $settings['voucher_type'] }}”.</div>
        </div>
    </div>

    @if ($ledgers)
        <details class="card mb-4">
            <summary class="cursor-pointer px-5 py-3 text-[13px] font-semibold text-ink">{{ count($ledgers) }} ledgers used – create these in Tally first (exact names)</summary>
            <div class="flex flex-wrap gap-1.5 border-t border-line px-5 py-3">@foreach ($ledgers as $l)<span class="rounded-lg bg-soft px-2 py-1 font-mono text-[12px] text-ink2">{{ $l }}</span>@endforeach</div>
        </details>
    @endif

    <div class="space-y-3">
        @forelse ($vouchers as $v)
            <div class="card overflow-hidden">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-line px-4 py-2.5 sm:px-5">
                    <span class="grid h-8 w-8 place-items-center rounded-lg bg-soft text-ink2"><x-icon :name="$srcIcon[$v['source']] ?? 'doc'" class="h-4 w-4"/></span>
                    <span class="text-[13px] font-semibold text-ink">{{ $v['date']->format('d M Y') }}</span>
                    @if ($v['url'])<a href="{{ $v['url'] }}" class="font-mono text-xs font-semibold text-brand-700 hover:underline">{{ $v['number'] }}</a>@else<span class="font-mono text-xs">{{ $v['number'] }}</span>@endif
                    <span class="rounded-full bg-soft px-2 py-0.5 text-[11px] font-semibold capitalize text-ink2">{{ $v['source'] }}</span>
                    @unless ($v['balanced'])<span class="rounded-full bg-rose-500/10 px-2 py-0.5 text-[11px] font-semibold text-rose-600">Unbalanced</span>@endunless
                    <span class="ml-auto font-display text-[14px] font-bold tnum text-ink">{{ inr($v['debit']) }}</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-[13px]">
                        <tbody class="divide-y divide-line">
                            @foreach ($v['lines'] as $l)
                                <tr><td class="px-4 py-1.5 sm:px-5 {{ $l['amount'] < 0 ? 'pl-10 sm:pl-12' : '' }}">{{ $l['amount'] >= 0 ? 'Dr' : 'Cr' }} &nbsp;{{ $l['ledger'] }}</td>
                                    <td class="w-32 px-3 py-1.5 text-right tnum">{{ $l['amount'] >= 0 ? inr($l['amount'], 2, false) : '' }}</td>
                                    <td class="w-32 px-4 py-1.5 text-right tnum sm:pr-5">{{ $l['amount'] < 0 ? inr(-$l['amount'], 2, false) : '' }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="border-t border-line bg-soft/40 px-4 py-2 text-[12px] text-ink3 sm:px-5">{{ $v['narration'] }}</div>
            </div>
        @empty
            <div class="card px-5 py-12 text-center text-sm text-ink3">No posted depreciation, disposals or additions in this period.</div>
        @endforelse
    </div>
</x-app-layout>
