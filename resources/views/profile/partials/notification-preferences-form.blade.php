@php $p = $user->alertPreferences(); @endphp
<section id="alerts" x-data="{ on: @js($p['email']) }">
    <header>
        <h2 class="font-display text-[16px] font-bold text-ink">Email alerts</h2>
        <p class="mt-1 text-[13px] text-ink3">A daily digest of what needs attention, plus instant emails for approvals. Sent to {{ $user->email }}.</p>
    </header>
    <form method="POST" action="{{ route('profile.alerts') }}" class="mt-5 space-y-3">
        @csrf @method('PATCH')
        <label class="flex items-center gap-3 rounded-xl border border-line px-3 py-2.5">
            <input type="checkbox" name="email" value="1" x-model="on" class="rounded border-slate-300 text-brand-600" @checked($p['email'])>
            <span class="text-[13.5px] font-semibold text-ink">Send me email alerts</span>
        </label>
        <div class="space-y-2 pl-1" :class="on ? '' : 'pointer-events-none opacity-50'">
            @foreach (\App\Models\User::ALERT_CATEGORIES as $k => [$label, $help])
                <label class="flex items-start gap-3">
                    <input type="checkbox" name="{{ $k }}" value="1" class="mt-0.5 rounded border-slate-300 text-brand-600" @checked($p[$k])>
                    <span><span class="block text-[13px] font-medium text-ink">{{ $label }}</span><span class="block text-[12px] text-ink3">{{ $help }}</span></span>
                </label>
            @endforeach
        </div>
        <div class="flex items-center gap-3 pt-2">
            <button class="btn-primary">Save alerts</button>
            @if (session('status') === 'alerts-updated')<span class="text-[12.5px] text-emerald-600">Saved.</span>@endif
        </div>
    </form>
</section>
