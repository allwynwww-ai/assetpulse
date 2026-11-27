@php $L = \App\Services\Accounting\JournalExporter::class; @endphp
<x-app-layout title="Ledger mapping">
    <x-slot name="header">
        <x-page-header title="Tally ledger mapping" subtitle="Ledger names used in exported journals. They must match your Tally ledgers exactly." icon="sliders" :crumbs="['Journal export' => route('journal.index'), 'Ledger mapping' => null]"/>
    </x-slot>
    <form method="POST" action="{{ route('journal.ledgers.save') }}" class="max-w-5xl space-y-4">
        @csrf @method('PUT')
        <div class="card">
            <div class="border-b border-line px-5 py-3 font-display text-[15px] font-bold text-ink">Company ledgers</div>
            <div class="card-body grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($L::LABELS as $k => $label)
                    <div><label class="form-label">{{ $label }}</label><input name="{{ $k }}" value="{{ old($k, $settings[$k]) }}" maxlength="100" class="form-input" placeholder="{{ $L::DEFAULTS[$k] }}"></div>
                @endforeach
                <label class="flex items-center gap-2 self-end pb-2 text-[13px]"><input type="hidden" name="use_vendor_ledgers" value="0"><input type="checkbox" name="use_vendor_ledgers" value="1" @checked(old('use_vendor_ledgers', $settings['use_vendor_ledgers'])) class="rounded border-slate-300 text-brand-600"> Credit additions to the vendor's ledger (vendor name)</label>
            </div>
        </div>
        <div class="card">
            <div class="border-b border-line px-5 py-3"><div class="font-display text-[15px] font-bold text-ink">Per asset category</div><div class="text-[12px] text-ink3">Blank = the category's GL code (shown greyed), else the company default above.</div></div>
            <div class="divide-y divide-line">
                @foreach ($categories as $c)
                    <div class="grid gap-3 px-5 py-3 lg:grid-cols-[minmax(0,14rem)_1fr_1fr_1fr] lg:items-center">
                        <div class="min-w-0"><div class="font-mono text-xs font-semibold text-brand-700">{{ $c->code }}</div><div class="truncate text-[13px] text-ink">{{ $c->name }}</div></div>
                        @foreach ($L::CATEGORY_LEDGERS as $role => [$gl, $def, $label])
                            <div><label class="form-label lg:sr-only">{{ $label }}</label>
                                <input name="categories[{{ $c->id }}][{{ $role }}]" value="{{ old("categories.$c->id.$role", $settings['categories'][$c->id][$role] ?? '') }}" maxlength="100" class="form-input py-1.5 text-sm" placeholder="{{ $c->{$gl} ?: $settings[$def] }}" aria-label="{{ $c->code }} {{ $label }}"></div>
                        @endforeach
                    </div>
                @endforeach
            </div>
            <div class="hidden border-t border-line px-5 py-2 text-[11.5px] text-ink3 lg:grid lg:grid-cols-[minmax(0,14rem)_1fr_1fr_1fr] lg:gap-3"><span></span><span>Asset ledger</span><span>Accumulated depreciation</span><span>Depreciation expense</span></div>
        </div>
        <div class="flex justify-end"><button class="btn-primary">Save mapping</button></div>
    </form>
</x-app-layout>
