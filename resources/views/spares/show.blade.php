@php
    $canWrite = auth()->user()->canManageAssets();
    $q3 = fn ($v) => rtrim(rtrim(number_format((float) $v, 3), '0'), '.');
    $oh = $part->onHand();
    $today = now()->toDateString();
    $locSelect = fn ($name = 'location_id', $label = 'Location') => '<div><label class="form-label">'.$label.' *</label><select name="'.$name.'" class="form-input" required>'.collect($locations)->map(fn ($n, $id) => '<option value="'.$id.'">'.e($n).'</option>')->implode('').'</select></div>';
@endphp
<x-app-layout :title="$part->part_code">
    <x-slot name="header">
        <x-page-header :title="$part->name" icon="package" :crumbs="['Spare parts' => route('spare-parts.index'), $part->part_code => null]">
            <a href="{{ route('spare-parts.ledger', ['part' => $part->id]) }}" class="btn-secondary"><x-icon name="list" class="h-4 w-4"/> Ledger</a>
            @if ($canWrite)<a href="{{ route('spare-parts.edit', $part) }}" class="btn-secondary"><x-icon name="pencil" class="h-4 w-4"/> Edit</a>@endif
        </x-page-header>
        <div class="mt-3 flex flex-wrap items-center gap-2 text-sm"><span class="rounded-md bg-brand-50 px-2 py-0.5 font-mono text-xs font-semibold text-brand-700 ring-1 ring-brand-200">{{ $part->part_code }}</span>@include('spares._status', ['status' => $part->stockStatus($oh)])@unless ($part->is_active)<x-pill value="inactive"/>@endunless</div>
    </x-slot>

    @if ($errors->any())<div class="mb-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300">{{ $errors->first() }}</div>@endif

    <div class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
        <div class="card p-4"><div class="stat-label">On hand</div><div class="stat-value">{{ $q3($oh) }} <span class="text-sm font-medium text-ink3">{{ $part->uom }}</span></div></div>
        <div class="card p-4"><div class="stat-label">Min / reorder</div><div class="stat-value">{{ $q3($part->min_level) }} / {{ $q3($part->reorder_level) }}</div>@if ($part->reorder_qty)<div class="text-xs text-ink3">Order {{ $q3($part->reorder_qty) }} {{ $part->uom }}</div>@endif</div>
        <div class="card p-4"><div class="stat-label">Moving avg cost</div><div class="stat-value tnum">{{ inr($part->unit_cost) }}</div></div>
        <div class="card p-4"><div class="stat-label">Stock value</div><div class="stat-value tnum">{{ inr($oh * (float) $part->unit_cost, 0) }}</div></div>
        <div class="card p-4"><div class="stat-label">Supplier</div><div class="text-sm font-semibold text-ink">{{ $part->vendor?->name ?? '—' }}</div><div class="text-xs text-ink3">{{ $part->category }} {{ $part->bin_location ? '· bin '.$part->bin_location : '' }}</div></div>
    </div>

    <div class="grid gap-6 xl:grid-cols-3">
        <div class="space-y-6 xl:col-span-2">
            <div class="card">
                <div class="card-header"><div class="card-title">Stock by location</div></div>
                <div class="divide-y divide-line">
                    @forelse ($part->stocks as $s)
                        <div class="flex items-center justify-between px-5 py-2.5 text-[13px]"><span>{{ $s->location?->name }}</span><span class="tnum font-semibold">{{ $q3($s->quantity) }} {{ $part->uom }}</span></div>
                    @empty
                        <div class="px-5 py-6 text-center text-sm text-ink3">No stock yet – post a receipt.</div>
                    @endforelse
                </div>
            </div>
            <div class="card">
                <div class="card-header"><div class="card-title">Stock ledger</div></div>
                @include('spares._movements', ['showPart' => false])
                @if ($movements->hasPages())<div class="border-t border-line px-5 py-3">{{ $movements->links() }}</div>@endif
            </div>
        </div>

        @if ($canWrite)
            <div class="card self-start" x-data="{ tab: 'receive' }">
                <div class="no-sb flex gap-1 overflow-x-auto border-b border-line px-3 pt-2 text-[13px]">
                    @foreach (['receive' => 'Receive', 'issue' => 'Issue', 'return' => 'Return', 'adjust' => 'Count', 'transfer' => 'Transfer'] as $k => $l)
                        <button type="button" @click="tab = '{{ $k }}'" class="-mb-px shrink-0 border-b-2 px-3 py-2" :class="tab === '{{ $k }}' ? 'border-brand-500 font-semibold text-ink' : 'border-transparent text-ink3'">{{ $l }}</button>
                    @endforeach
                </div>
                <form x-show="tab === 'receive'" method="POST" action="{{ route('spare-parts.receive', $part) }}" class="card-body space-y-3">@csrf
                    {!! $locSelect() !!}
                    <div class="grid grid-cols-2 gap-3"><div><label class="form-label">Quantity *</label><input type="number" step="0.001" min="0.001" name="quantity" required class="form-input tnum"></div><div><label class="form-label">Unit cost (₹) *</label><input type="number" step="0.01" min="0" name="unit_cost" value="{{ (float) $part->unit_cost ?: '' }}" required class="form-input tnum"></div></div>
                    <div class="grid grid-cols-2 gap-3"><div><label class="form-label">Date *</label><input type="date" name="movement_date" value="{{ $today }}" max="{{ $today }}" required class="form-input"></div><div><label class="form-label">Invoice / GRN</label><input name="reference" maxlength="60" class="form-input"></div></div>
                    <div><label class="form-label">Supplier</label><select name="vendor_id" class="form-input"><option value="">{{ $part->vendor?->name ?? '—' }}</option>@foreach ($vendors as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></div>
                    <button class="btn-primary w-full">Post receipt</button>
                </form>
                <form x-show="tab === 'issue'" x-cloak method="POST" action="{{ route('spare-parts.issue', $part) }}" class="card-body space-y-3">@csrf
                    {!! $locSelect() !!}
                    <div><label class="form-label">Work order *</label><select name="work_order_id" required class="form-input"><option value="">Choose an open WO</option>@foreach ($openWos as $wo)<option value="{{ $wo->id }}">{{ $wo->wo_number }} · {{ $wo->asset?->asset_code }} · {{ \Illuminate\Support\Str::limit($wo->title, 40) }}</option>@endforeach</select></div>
                    <div class="grid grid-cols-2 gap-3"><div><label class="form-label">Quantity *</label><input type="number" step="0.001" min="0.001" name="quantity" required class="form-input tnum"></div><div><label class="form-label">Date *</label><input type="date" name="movement_date" value="{{ $today }}" max="{{ $today }}" required class="form-input"></div></div>
                    <p class="form-help">Valued at the moving average {{ inr($part->unit_cost) }} and added to the WO's parts cost.</p>
                    <button class="btn-primary w-full">Issue to work order</button>
                </form>
                <form x-show="tab === 'return'" x-cloak method="POST" action="{{ route('spare-parts.return', $part) }}" class="card-body space-y-3">@csrf
                    {!! $locSelect('location_id', 'Return to location') !!}
                    <div><label class="form-label">Work order *</label><select name="work_order_id" required class="form-input"><option value="">Choose an open WO</option>@foreach ($openWos as $wo)<option value="{{ $wo->id }}">{{ $wo->wo_number }} · {{ \Illuminate\Support\Str::limit($wo->title, 40) }}</option>@endforeach</select></div>
                    <div class="grid grid-cols-2 gap-3"><div><label class="form-label">Quantity *</label><input type="number" step="0.001" min="0.001" name="quantity" required class="form-input tnum"></div><div><label class="form-label">Date *</label><input type="date" name="movement_date" value="{{ $today }}" max="{{ $today }}" required class="form-input"></div></div>
                    <button class="btn-secondary w-full">Return unused parts</button>
                </form>
                <form x-show="tab === 'adjust'" x-cloak method="POST" action="{{ route('spare-parts.adjust', $part) }}" class="card-body space-y-3">@csrf
                    {!! $locSelect() !!}
                    <div class="grid grid-cols-2 gap-3"><div><label class="form-label">Counted qty *</label><input type="number" step="0.001" min="0" name="counted_qty" required class="form-input tnum"></div><div><label class="form-label">Date *</label><input type="date" name="movement_date" value="{{ $today }}" max="{{ $today }}" required class="form-input"></div></div>
                    <div><label class="form-label">Reason *</label><input name="remarks" required minlength="3" maxlength="500" class="form-input" placeholder="Quarterly physical verification"></div>
                    <button class="btn-secondary w-full">Post count difference</button>
                </form>
                <form x-show="tab === 'transfer'" x-cloak method="POST" action="{{ route('spare-parts.transfer', $part) }}" class="card-body space-y-3">@csrf
                    {!! $locSelect('location_id', 'From') !!} {!! $locSelect('to_location_id', 'To') !!}
                    <div class="grid grid-cols-2 gap-3"><div><label class="form-label">Quantity *</label><input type="number" step="0.001" min="0.001" name="quantity" required class="form-input tnum"></div><div><label class="form-label">Date *</label><input type="date" name="movement_date" value="{{ $today }}" max="{{ $today }}" required class="form-input"></div></div>
                    <button class="btn-secondary w-full">Transfer stock</button>
                </form>
            </div>
        @endif
    </div>
</x-app-layout>
