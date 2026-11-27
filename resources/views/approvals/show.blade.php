@php
    $p = $r->payload ?? [];
    $name = fn ($model, $id, $col = 'name') => $id ? ($model::withTrashed()->find($id)?->{$col} ?? '#'.$id) : null;
    $details = match ($r->action) {
        'asset_addition' => [
            ['Asset name', $p['name'] ?? null], ['Asset code', ($p['asset_code'] ?? null) ?: 'Auto on approval'],
            ['Category', $name(\App\Models\AssetCategory::class, $p['asset_category_id'] ?? null)], ['Location', $name(\App\Models\Location::class, $p['location_id'] ?? null)],
            ['Cost', isset($p['original_cost']) ? inr((float) $p['original_cost']) : null], ['Salvage', isset($p['residual_value']) ? inr((float) $p['residual_value']) : null],
            ['Put to use', fmt_date($p['capitalization_date'] ?? null)], ['Useful life', ($p['useful_life_years'] ?? 0).' yrs '.($p['useful_life_months'] ?? 0).' mths'],
            ['Vendor', $name(\App\Models\Vendor::class, $p['vendor_id'] ?? null)], ['Invoice', $p['invoice_number'] ?? null],
        ],
        'transfer' => [
            ['Asset', $r->asset ? $r->asset->asset_code.' – '.$r->asset->name : null], ['Transfer date', fmt_date($p['transfer_date'] ?? null)],
            ['From', $r->asset?->location?->name], ['To location', $name(\App\Models\Location::class, $p['to_location_id'] ?? null)],
            ['To department', $name(\App\Models\Department::class, $p['to_department_id'] ?? null)], ['To cost center', $name(\App\Models\CostCenter::class, $p['to_cost_center_id'] ?? null, 'code')],
            ['New custodian', $p['to_custodian'] ?? null], ['Reason', $p['reason'] ?? null],
        ],
        'disposal' => [
            ['Asset', $r->asset ? $r->asset->asset_code.' – '.$r->asset->name : null], ['Disposal date', fmt_date($p['disposal_date'] ?? null)],
            ['Type', \App\Models\AssetDisposal::TYPES[$p['disposal_type'] ?? ''] ?? null], ['Buyer', trim(($p['buyer_name'] ?? '').' '.(($p['buyer_gstin'] ?? null) ? '· '.$p['buyer_gstin'] : '')) ?: null],
            ['Sale value', isset($p['sale_value']) ? inr((float) $p['sale_value']) : null], ['Disposal cost', isset($p['disposal_cost']) ? inr((float) $p['disposal_cost']) : null],
            ['NBV (est.)', inr((float) $r->amount)], ['Reason', $p['reason'] ?? null],
        ],
        default => [],
    };
    $levels = $r->rule_snapshot['levels'] ?? [];
@endphp
<x-app-layout :title="$r->request_number">
    <x-slot name="header">
        <x-page-header :title="$r->action_label.' – '.$r->request_number" :subtitle="'Raised by '.($r->maker?->name ?? '—').' on '.$r->created_at->format('d M Y, h:i A')" icon="check-circle" :crumbs="['Approvals' => route('approvals.index'), $r->request_number => null]">
            <x-pill :value="$r->status"/>
            @if ($r->result_url)<a href="{{ $r->result_url }}" class="btn-secondary"><x-icon name="eye" class="h-4 w-4"/> View result</a>@endif
        </x-page-header>
    </x-slot>
    @error('approval')<div class="mb-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300">{{ $message }}</div>@enderror
    @if ($errors->has('asset_id') || $errors->has('transfer_date') || $errors->has('disposal_date'))<div class="mb-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ $errors->first('asset_id') ?: ($errors->first('transfer_date') ?: $errors->first('disposal_date')) }}</div>@endif

    <div class="grid gap-5 xl:grid-cols-12">
        <div class="space-y-5 xl:col-span-8">
            <div class="card">
                <div class="card-body">
                    <p class="text-[14px] text-ink">{{ $r->summary }}</p>
                    <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3.5 sm:grid-cols-3">
                        @foreach ($details as [$l, $v])
                            @if (filled($v))<div><dt class="text-[11.5px] text-ink3">{{ $l }}</dt><dd class="mt-0.5 text-[13px] font-medium text-ink">{{ $v }}</dd></div>@endif
                        @endforeach
                    </dl>
                </div>
            </div>

            @if ($canDecide)
                <div class="card" x-data="{ mode: 'approve' }">
                    <div class="card-body space-y-3">
                        <h2 class="font-display text-[15px] font-bold text-ink">Your decision <span class="text-[12px] font-normal text-ink3">· level {{ $r->current_level }} of {{ $r->levels_required }}</span></h2>
                        <div class="flex gap-2">
                            <button type="button" @click="mode = 'approve'" :class="mode === 'approve' ? 'border-emerald-500 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300' : 'border-line text-ink3'" class="flex-1 rounded-xl border px-3 py-2 text-[13px] font-semibold">Approve</button>
                            <button type="button" @click="mode = 'reject'" :class="mode === 'reject' ? 'border-rose-500 bg-rose-500/10 text-rose-700 dark:text-rose-300' : 'border-line text-ink3'" class="flex-1 rounded-xl border px-3 py-2 text-[13px] font-semibold">Reject</button>
                        </div>
                        <form method="POST" :action="mode === 'approve' ? @js(route('approvals.approve', $r)) : @js(route('approvals.reject', $r))" class="space-y-3">
                            @csrf
                            <textarea name="comment" rows="2" class="form-input" :placeholder="mode === 'approve' ? 'Comment (optional)' : 'Reason for rejecting (required)'" :required="mode === 'reject'">{{ old('comment') }}</textarea>
                            @error('comment')<p class="form-error">{{ $message }}</p>@enderror
                            <button class="btn-primary w-full justify-center sm:w-auto" x-text="mode === 'approve' ? '{{ $r->current_level < $r->levels_required ? 'Approve level '.$r->current_level : 'Approve and apply' }}' : 'Reject request'">Approve</button>
                        </form>
                    </div>
                </div>
            @elseif ($r->status === 'pending')
                <div class="rounded-xl border border-amber-200 bg-amber-50/70 px-4 py-3 text-[13px] text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
                    Waiting for {{ \App\Enums\Role::tryFrom($r->current_role)?->label() }} approval (level {{ $r->current_level }} of {{ $r->levels_required }}).
                    @if (auth()->id() === $r->maker_id) You raised this request, so someone else has to approve it.@endif
                </div>
            @endif
            @if ($r->status === 'pending' && (auth()->id() === $r->maker_id || auth()->user()->canManageMasters()))
                <form method="POST" action="{{ route('approvals.cancel', $r) }}" onsubmit="return confirm('Cancel this request?')">@csrf<button class="btn-secondary btn-sm">Cancel request</button></form>
            @endif
        </div>

        <div class="xl:col-span-4">
            <div class="card">
                <div class="px-5 pb-2 pt-4"><h2 class="font-display text-[15px] font-bold text-ink">Approval trail</h2><p class="text-[12px] text-ink3">Amount {{ inr((float) $r->amount) }}</p></div>
                <ol class="space-y-3 px-5 pb-5">
                    <li class="flex gap-3"><span class="mt-0.5 grid h-6 w-6 shrink-0 place-items-center rounded-full bg-brand-500/10 text-brand-600"><x-icon name="user" class="h-3.5 w-3.5"/></span><div><div class="text-[13px] font-semibold text-ink">Raised by {{ $r->maker?->name }}</div><div class="text-[11.5px] text-ink3">{{ $r->created_at->format('d M Y, h:i A') }}</div>@if ($r->maker_comment)<div class="mt-1 text-[12px] text-ink2">“{{ $r->maker_comment }}”</div>@endif</div></li>
                    @foreach ($levels as $i => $role)
                        @php $step = $r->steps->firstWhere('level', $i + 1); @endphp
                        <li class="flex gap-3">
                            <span class="mt-0.5 grid h-6 w-6 shrink-0 place-items-center rounded-full {{ $step ? ($step->decision === 'approved' ? 'bg-emerald-500/15 text-emerald-600' : 'bg-rose-500/15 text-rose-600') : 'bg-soft text-ink3' }}"><x-icon :name="$step ? ($step->decision === 'approved' ? 'check' : 'x') : 'clock'" class="h-3.5 w-3.5"/></span>
                            <div>
                                <div class="text-[13px] font-semibold text-ink">Level {{ $i + 1 }} · {{ \App\Enums\Role::tryFrom($role)?->label() }}</div>
                                @if ($step)
                                    <div class="text-[11.5px] text-ink3">{{ ucfirst($step->decision) }} by {{ $step->user_name }} · {{ $step->decided_at->format('d M Y, h:i A') }}</div>
                                    @if ($step->comment)<div class="mt-1 text-[12px] text-ink2">“{{ $step->comment }}”</div>@endif
                                @else
                                    <div class="text-[11.5px] text-ink3">{{ $r->status === 'pending' && $r->current_level === $i + 1 ? 'Waiting' : '—' }}</div>
                                @endif
                            </div>
                        </li>
                    @endforeach
                    @if (in_array($r->status, ['cancelled']))<li class="text-[12px] text-ink3">Cancelled {{ $r->decided_at?->format('d M Y, h:i A') }}</li>@endif
                </ol>
            </div>
        </div>
    </div>
</x-app-layout>
