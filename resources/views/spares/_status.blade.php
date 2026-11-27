@php [$sl, $st] = \App\Models\SparePart::STATUS[$status]; @endphp
<span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold {{ ['rose' => 'bg-rose-500/10 text-rose-600 dark:text-rose-300', 'amber' => 'bg-amber-500/15 text-amber-700 dark:text-amber-300', 'emerald' => 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'][$st] }}">{{ $sl }}</span>
