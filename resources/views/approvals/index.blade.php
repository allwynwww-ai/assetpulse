@php
    $rowsFor = $tab === 'inbox' ? $inbox : $list;
    $actionIcon = ['asset_addition' => 'plus', 'transfer' => 'arrows', 'disposal' => 'archive'];
@endphp
<x-app-layout title="Approvals">
    <x-slot name="header">
        <x-page-header title="Approvals" subtitle="Maker-checker for asset additions, transfers and disposals. Changes apply only after final approval." icon="check-circle" :crumbs="['Operations' => null, 'Approvals' => null]">
            @if (auth()->user()->canManageMasters())<a href="{{ route('approvals.rules') }}" class="btn-secondary"><x-icon name="sliders" class="h-4 w-4"/> Approval rules</a>@endif
        </x-page-header>
    </x-slot>

    <div class="mb-4 grid gap-3 sm:grid-cols-3">
        @foreach (\App\Models\ApprovalRule::ACTIONS as $a => [$label, $basis])
            @php $rule = $rules[$a] ?? null; @endphp
            <div class="card flex items-center gap-3 px-4 py-3">
                <span class="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-brand-500/10 text-brand-600 dark:text-brand-300"><x-icon :name="$actionIcon[$a]" class="h-4 w-4"/></span>
                <div class="min-w-0">
                    <div class="text-[13px] font-semibold text-ink">{{ $label }}</div>
                    <div class="truncate text-[11.5px] text-ink3">
                        @if ($rule?->is_active)
                            From {{ inr_short((float) $rule->min_amount) }} · {{ \App\Enums\Role::from($rule->level1_role)->label() }}@if ($rule->level2_role) → {{ \App\Enums\Role::from($rule->level2_role)->label() }}{{ $rule->level2_min_amount !== null ? ' from '.inr_short((float) $rule->level2_min_amount) : '' }}@endif
                        @else
                            No approval needed
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="card">
        <div class="no-sb flex gap-1 overflow-x-auto border-b border-line px-3 pt-2 text-[13px]">
            @foreach (['inbox' => 'Waiting for me', 'mine' => 'My requests', 'all' => 'All requests'] as $k => $l)
                <a href="{{ route('approvals.index', ['tab' => $k]) }}" class="-mb-px shrink-0 border-b-2 px-3 py-2 {{ $tab === $k ? 'border-brand-500 font-semibold text-ink' : 'border-transparent text-ink3' }}">{{ $l }} @if ($counts[$k])<span class="ml-1 rounded-full bg-amber-500/15 px-1.5 text-[11px] font-semibold text-amber-700 dark:text-amber-300">{{ $counts[$k] }}</span>@endif</a>
            @endforeach
        </div>
        <div class="divide-y divide-line">
            @forelse ($rowsFor as $r)
                <a href="{{ route('approvals.show', $r) }}" class="flex items-start gap-3 px-4 py-3 hover:bg-soft/60 sm:px-5">
                    <span class="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-soft text-ink2"><x-icon :name="$actionIcon[$r->action] ?? 'doc'" class="h-4 w-4"/></span>
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1"><span class="font-mono text-xs font-semibold text-brand-700">{{ $r->request_number }}</span><span class="text-[13px] font-semibold text-ink">{{ $r->action_label }}</span><x-pill :value="$r->status"/>
                            @if ($r->status === 'pending')<span class="text-[11px] text-ink3">Level {{ $r->current_level }}/{{ $r->levels_required }} · {{ \App\Enums\Role::tryFrom($r->current_role)?->label() }}</span>@endif</div>
                        <div class="mt-0.5 line-clamp-2 text-[12.5px] text-ink2">{{ $r->summary }}</div>
                        <div class="mt-0.5 text-[11.5px] text-ink3">{{ $r->maker?->name }} · {{ $r->created_at->format('d M Y, h:i A') }}</div>
                    </div>
                    <div class="shrink-0 text-right font-display text-[14px] font-bold tnum text-ink">{{ inr_short((float) $r->amount) }}</div>
                </a>
            @empty
                <div class="px-5 py-12 text-center text-sm text-ink3">{{ $tab === 'inbox' ? 'Nothing is waiting for your approval.' : 'No requests here.' }}</div>
            @endforelse
        </div>
        @if ($list && method_exists($list, 'links'))<div class="border-t border-line px-5 py-3">{{ $list->links() }}</div>@endif
    </div>
</x-app-layout>
