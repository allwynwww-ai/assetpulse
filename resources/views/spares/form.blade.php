<x-app-layout :title="$part->exists ? 'Edit '.$part->part_code : 'Add spare part'">
    <x-slot name="header">
        <x-page-header :title="$part->exists ? 'Edit '.$part->part_code : 'Add spare part'" icon="package" :crumbs="['Spare parts' => route('spare-parts.index'), ($part->exists ? $part->part_code : 'New') => null]"/>
    </x-slot>
    <form method="POST" action="{{ $part->exists ? route('spare-parts.update', $part) : route('spare-parts.store') }}" class="card max-w-4xl">
        @csrf @if ($part->exists) @method('PUT') @endif
        <div class="card-body grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ([['part_code', 'Part code *', 'text', 'HYD-SEAL-80'], ['name', 'Name *', 'text', ''], ['category', 'Category', 'text', 'Hydraulics'], ['make_model', 'Make / model', 'text', ''], ['uom', 'Unit *', 'text', 'Nos'], ['bin_location', 'Bin / rack', 'text', 'R2-B3'], ['min_level', 'Minimum level', 'number', ''], ['reorder_level', 'Reorder level', 'number', ''], ['reorder_qty', 'Reorder quantity', 'number', '']] as [$f, $l, $t, $ph])
                <div><label class="form-label">{{ $l }}</label><input type="{{ $t }}" @if ($t === 'number') step="0.001" min="0" @endif name="{{ $f }}" value="{{ old($f, $t === 'number' && $part->$f !== null ? (float) $part->$f : $part->$f) }}" placeholder="{{ $ph }}" class="form-input {{ $t === 'number' ? 'tnum' : '' }}">@error($f)<p class="form-error">{{ $message }}</p>@enderror</div>
            @endforeach
            <div><label class="form-label">Preferred supplier</label><select name="vendor_id" class="form-input"><option value="">—</option>@foreach ($vendors as $id => $n)<option value="{{ $id }}" @selected(old('vendor_id', $part->vendor_id) == $id)>{{ $n }}</option>@endforeach</select></div>
            <div class="sm:col-span-2"><label class="form-label">Notes</label><textarea name="notes" rows="2" class="form-input">{{ old('notes', $part->notes) }}</textarea></div>
            <label class="flex items-center gap-2 self-end pb-2 text-[13px]"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $part->is_active ?? true)) class="rounded border-slate-300 text-brand-600"> Active</label>
        </div>
        @unless ($part->exists)
            <div class="border-t border-line px-5 py-4">
                <div class="mb-3 text-[13px] font-semibold text-ink">Opening stock (optional)</div>
                <div class="grid gap-4 sm:grid-cols-3">
                    <div><label class="form-label">Location</label><select name="opening_location_id" class="form-input"><option value="">—</option>@foreach ($locations as $id => $n)<option value="{{ $id }}" @selected(old('opening_location_id') == $id)>{{ $n }}</option>@endforeach</select>@error('opening_location_id')<p class="form-error">{{ $message }}</p>@enderror</div>
                    <div><label class="form-label">Quantity</label><input type="number" step="0.001" min="0" name="opening_qty" value="{{ old('opening_qty') }}" class="form-input tnum"></div>
                    <div><label class="form-label">Unit cost (₹)</label><input type="number" step="0.01" min="0" name="opening_cost" value="{{ old('opening_cost') }}" class="form-input tnum"></div>
                </div>
            </div>
        @endunless
        <div class="flex justify-end gap-2 border-t border-line px-5 py-4"><a href="{{ $part->exists ? route('spare-parts.show', $part) : route('spare-parts.index') }}" class="btn-secondary">Cancel</a><button class="btn-primary">Save part</button></div>
    </form>
</x-app-layout>
