<x-app-layout title="Import opening register">
    <x-slot name="header">
        <x-page-header title="Import opening asset register" subtitle="Bring your existing fixed asset register in one go – cost, opening accumulated depreciation and all." icon="upload" :crumbs="['Asset register' => route('assets.index'), 'Import' => null]">
            <a href="{{ route('assets.import.template') }}" class="btn-secondary"><x-icon name="download" class="h-4 w-4"/> Download template</a>
        </x-page-header>
    </x-slot>

    <div class="grid gap-5 lg:grid-cols-12">
        <div class="space-y-5 lg:col-span-7">
            <form method="POST" action="{{ route('assets.import.upload') }}" enctype="multipart/form-data" class="card" x-data="{ name: '' }">
                @csrf
                <div class="card-body space-y-4">
                    <ol class="grid gap-3 sm:grid-cols-3">
                        @foreach ([['1', 'Download', 'Get the template – it lists your categories, locations and cost centers.'], ['2', 'Fill & upload', 'One row per asset. Excel (.xlsx) or CSV, up to 5,000 rows.'], ['3', 'Preview & commit', 'Every row is checked. Nothing is saved until you commit, and then all rows go in together.']] as [$n, $t, $d])
                            <li class="rounded-xl border border-line bg-soft/50 p-3">
                                <div class="flex items-center gap-2"><span class="grid h-6 w-6 place-items-center rounded-full bg-brand-500/10 text-[12px] font-bold text-brand-600 dark:text-brand-300">{{ $n }}</span><span class="text-[13px] font-semibold text-ink">{{ $t }}</span></div>
                                <p class="mt-1.5 text-[12px] leading-snug text-ink3">{{ $d }}</p>
                            </li>
                        @endforeach
                    </ol>
                    <label class="flex cursor-pointer flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-line px-4 py-8 text-center transition hover:border-brand-400 hover:bg-brand-500/5">
                        <x-icon name="upload" class="h-7 w-7 text-brand-500"/>
                        <span class="text-[13.5px] font-semibold text-ink" x-text="name || 'Choose the filled-in template'">Choose the filled-in template</span>
                        <span class="text-[12px] text-ink3">.xlsx, .xls or .csv · max 5 MB</span>
                        <input type="file" name="file" accept=".xlsx,.xls,.csv" class="sr-only" required @change="name = $event.target.files[0]?.name || ''">
                    </label>
                    @error('file')<p class="form-error">{{ $message }}</p>@enderror
                </div>
                <div class="flex flex-col-reverse gap-2 border-t border-line px-5 py-3 sm:flex-row sm:justify-end">
                    <a href="{{ route('assets.import.template') }}" class="btn-secondary justify-center sm:hidden"><x-icon name="download" class="h-4 w-4"/> Template</a>
                    <button class="btn-primary justify-center"><x-icon name="eye" class="h-4 w-4"/> Upload &amp; preview</button>
                </div>
            </form>

            <div class="card">
                <div class="flex items-center justify-between px-5 pb-2 pt-4"><h2 class="font-display text-[15px] font-bold text-ink">Recent imports</h2></div>
                <div class="divide-y divide-line">
                    @forelse ($recent as $i)
                        <a href="{{ route('assets.import.show', $i) }}" class="flex items-center gap-3 px-5 py-2.5 hover:bg-soft/60">
                            <x-icon name="file" class="h-4 w-4 shrink-0 text-emerald-600"/>
                            <div class="min-w-0 flex-1">
                                <div class="truncate text-[13px] font-semibold text-ink">{{ $i->filename }}</div>
                                <div class="text-[11.5px] text-ink3">{{ $i->created_at->format('d M Y, h:i A') }} · {{ $i->user?->name }} · {{ $i->total_rows }} rows @if ($i->error_rows) · <span class="text-rose-600">{{ $i->error_rows }} with errors</span>@endif</div>
                            </div>
                            <x-pill :value="$i->status"/>
                        </a>
                    @empty
                        <div class="px-5 py-8 text-center text-sm text-ink3">No imports yet.</div>
                    @endforelse
                </div>
            </div>
        </div>

        <div class="lg:col-span-5">
            <div class="card">
                <div class="px-5 pb-2 pt-4"><h2 class="font-display text-[15px] font-bold text-ink">Template columns</h2><p class="text-[12px] text-ink3">* required. Headers are matched by name, so column order doesn’t matter.</p></div>
                <div class="max-h-[34rem] divide-y divide-line overflow-y-auto">
                    @foreach ($columns as $key => [$label, $req, $help])
                        <div class="flex gap-3 px-5 py-2">
                            <div class="w-44 shrink-0 text-[12.5px] font-semibold text-ink">{{ $label }}@if ($req)<span class="text-rose-600"> *</span>@endif</div>
                            <div class="text-[12px] text-ink3">{{ $help ?: '—' }}</div>
                        </div>
                    @endforeach
                </div>
                <div class="border-t border-line px-5 py-3 text-[12px] text-ink3">
                    Imported assets start depreciating from the day after the <b>opening balance date</b>; earlier depreciation is the opening accumulated figure. Opening-register imports are recorded in the audit log and are not routed through approval workflows.
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
