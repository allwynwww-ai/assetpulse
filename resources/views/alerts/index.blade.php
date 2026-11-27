@php
    $labels = \App\Models\User::ALERT_CATEGORIES;
    $toneCls = ['rose' => 'bg-rose-500/10 text-rose-600 dark:text-rose-300', 'amber' => 'bg-amber-500/15 text-amber-700 dark:text-amber-300', 'sky' => 'bg-sky-500/10 text-sky-700 dark:text-sky-300', 'emerald' => 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300', 'violet' => 'bg-violet-500/10 text-violet-700 dark:text-violet-300', 'brand' => 'bg-brand-500/10 text-brand-600 dark:text-brand-300'];
    $isAdmin = auth()->user()->canManageMasters();
@endphp
<x-app-layout title="Alerts">
    <x-slot name="header">
        <x-page-header title="Alerts" subtitle="Expiring warranties, insurance and AMCs, preventive maintenance and anything waiting on you." icon="bell" :crumbs="['Overview' => null, 'Alerts' => null]">
            <a href="{{ route('profile.edit') }}#alerts" class="btn-secondary"><x-icon name="mail" class="h-4 w-4"/> My email alerts</a>
            @if ($isAdmin)
                <form method="POST" action="{{ route('alerts.run') }}">@csrf<button class="btn-primary"><x-icon name="zap" class="h-4 w-4"/> Run daily jobs now</button></form>
            @endif
        </x-page-header>
    </x-slot>

    <div class="grid gap-5 xl:grid-cols-12">
        <div class="xl:col-span-8">
            <div class="no-sb -mx-1 mb-3 flex gap-1.5 overflow-x-auto px-1 pb-1">
                <a href="{{ route('alerts.index') }}" class="shrink-0 rounded-full border px-3 py-1.5 text-[12.5px] {{ ! $category ? 'border-brand-500 bg-brand-500/10 font-semibold text-brand-700 dark:text-brand-300' : 'border-line text-ink2' }}">All <span class="tnum">{{ $counts->sum() }}</span></a>
                @foreach ($labels as $k => [$l])
                    <a href="{{ route('alerts.index', ['category' => $k]) }}" class="shrink-0 rounded-full border px-3 py-1.5 text-[12.5px] {{ $category === $k ? 'border-brand-500 bg-brand-500/10 font-semibold text-brand-700 dark:text-brand-300' : 'border-line text-ink2' }}">{{ $l }} <span class="tnum">{{ $counts[$k] ?? 0 }}</span></a>
                @endforeach
            </div>
            <div class="card divide-y divide-line">
                @forelse ($items as $i)
                    <a href="{{ $i['url'] }}" class="flex items-start gap-3 px-4 py-3 hover:bg-soft/60 sm:px-5">
                        <span class="grid h-9 w-9 shrink-0 place-items-center rounded-xl {{ $toneCls[$i['tone']] ?? $toneCls['sky'] }}"><x-icon :name="$i['icon']" class="h-4 w-4"/></span>
                        <div class="min-w-0 flex-1">
                            <div class="text-[13.5px] font-semibold text-ink">{{ $i['title'] }}</div>
                            <div class="truncate text-[12px] text-ink3">{{ $i['detail'] }}</div>
                        </div>
                        <span class="hidden shrink-0 text-[11.5px] text-ink3 sm:block">{{ $labels[$i['category']][0] ?? '' }}</span>
                        <x-icon name="chev-right" class="mt-2 h-4 w-4 shrink-0 text-ink3"/>
                    </a>
                @empty
                    <div class="px-5 py-12 text-center text-sm text-ink3"><x-icon name="check-circle" class="mx-auto mb-2 h-8 w-8 text-emerald-500"/>Nothing needs attention right now.</div>
                @endforelse
            </div>
        </div>

        <div class="space-y-5 xl:col-span-4">
            <div class="card">
                <div class="px-5 pb-2 pt-4"><h2 class="font-display text-[15px] font-bold text-ink">Your email alerts</h2></div>
                <div class="space-y-1.5 px-5 pb-4 text-[13px]">
                    @if (! $prefs['email'])
                        <p class="text-ink3">Email alerts are <b>off</b> for you.</p>
                    @else
                        @foreach ($labels as $k => [$l])
                            <div class="flex items-center justify-between"><span class="text-ink2">{{ $l }}</span>@if ($prefs[$k])<span class="text-[12px] font-semibold text-emerald-600">On</span>@else<span class="text-[12px] text-ink3">Off</span>@endif</div>
                        @endforeach
                    @endif
                    <div class="flex gap-2 pt-2">
                        <a href="{{ route('profile.edit') }}#alerts" class="btn-secondary btn-sm">Change</a>
                        <form method="POST" action="{{ route('alerts.test') }}">@csrf<button class="btn-secondary btn-sm"><x-icon name="mail" class="h-3.5 w-3.5"/> Send me a test</button></form>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="px-5 pb-2 pt-4">
                    <h2 class="font-display text-[15px] font-bold text-ink">Daily job runs</h2>
                    <p class="text-[12px] text-ink3">Mailer: <span class="font-mono">{{ $mailer }}</span>@if ($mailer === 'log') – emails are written to the server log until SMTP is configured.@endif · {{ number_format($sentCount) }} alerts sent so far</p>
                </div>
                <div class="divide-y divide-line">
                    @forelse ($runs as $r)
                        @php $mine = collect($r->summary ?? [])->first(fn ($v, $k) => $k === \App\Support\Tenant::company()?->code); @endphp
                        <div class="px-5 py-2.5">
                            <div class="flex items-center justify-between text-[12.5px]"><span class="font-semibold text-ink">{{ $r->started_at?->format('d M Y, h:i A') }}</span><x-pill :value="$r->status === 'done' ? 'completed' : ($r->status === 'failed' ? 'overdue' : 'in_progress')">{{ ucfirst($r->status) }}</x-pill></div>
                            <div class="text-[11.5px] text-ink3">{{ ucfirst($r->trigger) }}@if (is_array($mine)) · {{ $mine['alerts']['items'] ?? 0 }} new alerts · {{ $mine['alerts']['emails'] ?? 0 }} emails @isset($mine['pm_work_orders']['created'])· {{ $mine['pm_work_orders']['created'] }} WOs raised @endisset @isset($mine['low_stock']['items'])· {{ $mine['low_stock']['items'] }} low-stock parts @endisset @endif</div>
                        </div>
                    @empty
                        <div class="px-5 py-6 text-center text-[12.5px] text-ink3">No runs yet. They start automatically each morning.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
