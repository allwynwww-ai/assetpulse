@php $ok = $import->total_rows - $import->error_rows; @endphp
<x-app-layout title="Import preview">
    <x-slot name="header">
        <x-page-header :title="'Import preview – '.$import->filename" :subtitle="'Uploaded '.$import->created_at->format('d M Y, h:i A').' by '.($import->user?->name ?? 'system')" icon="upload" :crumbs="['Asset register' => route('assets.index'), 'Import' => route('assets.import.index'), 'Preview' => null]">
            <x-pill :value="$import->status"/>
        </x-page-header>
    </x-slot>

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        @foreach ([['Rows', number_format($import->total_rows), 'text-ink'], ['Ready', number_format($ok), 'text-emerald-600'], ['With errors', number_format($import->error_rows), $import->error_rows ? 'text-rose-600' : 'text-ink'], ['Gross block', inr_short((float) $import->total_cost), 'text-ink'], ['Opening acc. dep.', inr_short((float) $import->total_opening_acc), 'text-ink']] as [$l, $v, $c])
            <div class="card px-4 py-3 {{ $loop->last ? 'col-span-2 lg:col-span-1' : '' }}"><div class="text-[12px] text-ink3">{{ $l }}</div><div class="mt-0.5 font-display text-[18px] font-bold tnum {{ $c }}">{{ $v }}</div></div>
        @endforeach
    </div>

    @error('import')<div class="mt-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300">{{ $message }}</div>@enderror

    @if ($import->status === 'previewed')
        <div class="mt-4 flex flex-col gap-3 rounded-xl border px-4 py-3 sm:flex-row sm:items-center sm:justify-between {{ $import->error_rows ? 'border-rose-200 bg-rose-50/70 dark:border-rose-500/30 dark:bg-rose-500/10' : 'border-emerald-200 bg-emerald-50/70 dark:border-emerald-500/30 dark:bg-emerald-500/10' }}">
            <div class="text-[13px] {{ $import->error_rows ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-800 dark:text-emerald-300' }}">
                @if ($import->error_rows)
                    <b>{{ $import->error_rows }} {{ Str::plural('row', $import->error_rows) }} need fixing.</b> The import is all-or-nothing – correct the file and upload it again.
                @else
                    <b>All {{ $ok }} rows are valid.</b> Committing adds them to the register in one step; if anything fails, nothing is saved.
                @endif
            </div>
            <div class="flex shrink-0 gap-2">
                <form method="POST" action="{{ route('assets.import.discard', $import) }}">@csrf<button class="btn-secondary w-full justify-center">Discard</button></form>
                @if ($import->error_rows)
                    <a href="{{ route('assets.import.index') }}" class="btn-primary justify-center"><x-icon name="upload" class="h-4 w-4"/> Upload corrected file</a>
                @else
                    <form method="POST" action="{{ route('assets.import.commit', $import) }}" x-data="{ busy: false }" @submit="busy = true">@csrf<button class="btn-primary w-full justify-center" :disabled="busy"><x-icon name="check" class="h-4 w-4"/> <span x-text="busy ? 'Importing…' : 'Commit {{ $ok }} assets'">Commit {{ $ok }} assets</span></button></form>
                @endif
            </div>
        </div>
    @elseif ($import->status === 'committed')
        <div class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50/70 px-4 py-3 text-[13px] text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-300">Committed {{ $import->committed_at?->format('d M Y, h:i A') }} – {{ $import->total_rows }} assets added. <a href="{{ route('assets.index') }}" class="font-semibold underline">Open the register</a></div>
    @endif

    @if ($import->rows)
        <div class="card mt-4">
            <div class="flex items-center gap-2 border-b border-line px-5 py-3 text-[13px]">
                <a href="{{ route('assets.import.show', $import) }}" class="rounded-lg px-2.5 py-1 {{ $filter !== 'errors' ? 'bg-soft font-semibold text-ink' : 'text-ink3' }}">All rows</a>
                <a href="{{ route('assets.import.show', [$import, 'filter' => 'errors']) }}" class="rounded-lg px-2.5 py-1 {{ $filter === 'errors' ? 'bg-soft font-semibold text-ink' : 'text-ink3' }}">Errors only ({{ $import->error_rows }})</a>
            </div>
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Row</th><th>Asset</th><th>Category</th><th>Location</th><th>Put to use</th><th class="text-right">Cost</th><th class="text-right">Opening acc. dep.</th><th class="text-right">NBV</th><th>Check</th></tr></thead>
                    <tbody>
                    @foreach ($rows as $r)
                        @php $d = $r['data'] ?? []; $bad = ! empty($r['errors']); @endphp
                        <tr class="{{ $bad ? 'bg-rose-50/60 dark:bg-rose-500/5' : '' }}">
                            <td class="text-xs text-ink3 tnum">{{ $r['line'] }}</td>
                            <td><div class="font-mono text-xs font-semibold text-brand-700">{{ $d['asset_code'] ?? '' ?: 'auto' }}</div><div class="line-clamp-2 min-w-[12rem] max-w-[18rem] text-sm text-ink2">{{ $d['name'] ?? $r['raw']['name'] ?? '—' }}</div></td>
                            <td class="text-sm">{{ $r['category_label'] ?? '—' }}</td>
                            <td class="text-sm">{{ $r['location_label'] ?? '—' }}</td>
                            <td class="whitespace-nowrap text-sm">{{ fmt_date($d['capitalization_date'] ?? null) }}</td>
                            <td class="text-right text-sm tnum">{{ isset($d['original_cost']) ? inr($d['original_cost']) : '—' }}</td>
                            <td class="text-right text-sm tnum">{{ inr($d['opening_accumulated_depreciation'] ?? 0) }}</td>
                            <td class="text-right text-sm font-semibold tnum">{{ isset($d['original_cost']) ? inr($d['original_cost'] - ($d['opening_accumulated_depreciation'] ?? 0)) : '—' }}</td>
                            <td class="min-w-[14rem]">
                                @if ($bad)
                                    <ul class="space-y-0.5 text-[12px] text-rose-700 dark:text-rose-300">@foreach ($r['errors'] as $e)<li>• {{ $e }}</li>@endforeach</ul>
                                @else
                                    <span class="inline-flex items-center gap-1 text-[12px] font-semibold text-emerald-600"><x-icon name="check-circle" class="h-4 w-4"/> OK</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</x-app-layout>
