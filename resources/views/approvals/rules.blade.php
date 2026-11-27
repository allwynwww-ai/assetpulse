<x-app-layout title="Approval rules">
    <x-slot name="header">
        <x-page-header title="Approval rules" subtitle="Which transactions need a second pair of eyes, from what amount, and who approves." icon="sliders" :crumbs="['Approvals' => route('approvals.index'), 'Rules' => null]"/>
    </x-slot>
    <form method="POST" action="{{ route('approvals.rules.save') }}" class="max-w-5xl space-y-4">
        @csrf @method('PUT')
        @foreach ($rules as $action => $rule)
            @php [$label, $basis] = \App\Models\ApprovalRule::ACTIONS[$action]; $f = "rules[$action]"; @endphp
            <div class="card" x-data="{ on: @js((bool) old("rules.$action.is_active", $rule->is_active)), l2: @js(old("rules.$action.level2_role", $rule->level2_role) ?? '') }">
                <div class="flex items-center justify-between gap-3 border-b border-line px-5 py-3">
                    <div><div class="font-display text-[15px] font-bold text-ink">{{ $label }}</div><div class="text-[12px] text-ink3">Amount = {{ strtolower($basis) }}</div></div>
                    <label class="flex items-center gap-2 text-[13px] font-semibold"><input type="hidden" name="{{ $f }}[is_active]" value="0"><input type="checkbox" name="{{ $f }}[is_active]" value="1" x-model="on" class="rounded border-slate-300 text-brand-600"> Needs approval</label>
                </div>
                <div class="card-body grid gap-4 sm:grid-cols-2 lg:grid-cols-4" :class="on ? '' : 'opacity-50'">
                    <div><label class="form-label">From amount (₹)</label><input type="number" step="0.01" min="0" name="{{ $f }}[min_amount]" value="{{ old("rules.$action.min_amount", (float) $rule->min_amount) }}" class="form-input tnum"><p class="form-help">0 = every {{ strtolower(\Illuminate\Support\Str::singular($label)) }}</p></div>
                    <div><label class="form-label">Level 1 approver</label><select name="{{ $f }}[level1_role]" class="form-input">@foreach ($roles as $k => $l)<option value="{{ $k }}" @selected(old("rules.$action.level1_role", $rule->level1_role) === $k)>{{ $l }}</option>@endforeach</select></div>
                    <div><label class="form-label">Level 2 approver</label><select name="{{ $f }}[level2_role]" x-model="l2" class="form-input"><option value="">None (single level)</option>@foreach ($roles as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                    <div x-show="l2" x-cloak><label class="form-label">Level 2 from (₹)</label><input type="number" step="0.01" min="0" name="{{ $f }}[level2_min_amount]" value="{{ old("rules.$action.level2_min_amount", $rule->level2_min_amount !== null ? (float) $rule->level2_min_amount : '') }}" class="form-input tnum" placeholder="Always"><p class="form-help">Blank = level 2 always applies</p></div>
                </div>
            </div>
        @endforeach
        <div class="rounded-xl border border-line bg-soft/50 px-4 py-3 text-[12.5px] text-ink3">The person who raises a request can never approve it, and one person cannot approve both levels. A Company Admin can also approve an Asset Manager level. Approved requests are applied with the same checks as a direct posting (period locks, dates).</div>
        <div class="flex justify-end"><button class="btn-primary">Save rules</button></div>
    </form>
</x-app-layout>
