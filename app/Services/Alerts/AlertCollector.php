<?php

namespace App\Services\Alerts;

use App\Models\AlertLog;
use App\Models\Asset;
use App\Models\AssetStatus;
use App\Models\PmSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Collects alert items for the current tenant. Used by the daily email digest
 * (only items whose milestone has not been emailed yet) and by the in-app
 * Alerts page (everything currently relevant).
 *
 * Item: key, category, tone, icon, title, detail, date, url, roles (null = anyone with the preference).
 */
class AlertCollector
{
    public const MILESTONES = [60, 30, 7, 0];
    public const EXPIRY_TYPES = [
        'warranty' => ['warranty_expiry_date', 'Warranty'],
        'insurance' => ['insurance_expiry_date', 'Insurance'],
        'amc' => ['amc_expiry_date', 'AMC'],
    ];

    /** @var array<int, callable(): array> extra sources registered by other modules (approvals, stock) */
    protected static array $sources = [];

    public static function register(string $name, callable $source): void
    {
        static::$sources[$name] = $source;
    }

    public function all(?Carbon $today = null): Collection
    {
        $today ??= now()->startOfDay();
        $items = collect($this->expiries($today))->merge($this->pm($today));
        foreach (static::$sources as $source) {
            $items = $items->merge($source($today));
        }

        return $items->values();
    }

    /** Items not yet emailed (by alert_key). Items with dedupe=false (reminders) are always included. */
    public function fresh(?Carbon $today = null): Collection
    {
        $all = $this->all($today);
        $sent = AlertLog::whereIn('alert_key', $all->pluck('key')->all())->pluck('alert_key')->flip();

        return $all->filter(fn ($i) => ! ($i['dedupe'] ?? true) || ! isset($sent[$i['key']]))->values();
    }

    public function expiries(Carbon $today): array
    {
        $closed = array_filter([AssetStatus::idFor(AssetStatus::DISPOSED), AssetStatus::idFor(AssetStatus::SCRAPPED)]);
        $horizon = $today->copy()->addDays(max(self::MILESTONES))->toDateString();
        $floor = $today->copy()->subDays(30)->toDateString(); // expired in the last 30 days still shows
        $out = [];
        foreach (self::EXPIRY_TYPES as $type => [$col, $label]) {
            $assets = Asset::query()->whereNotNull($col)->whereBetween($col, [$floor, $horizon])
                ->when($closed, fn ($q) => $q->whereNotIn('asset_status_id', $closed))
                ->orderBy($col)->get(['id', 'asset_code', 'name', $col, 'insurance_policy_number', 'amc_vendor']);
            foreach ($assets as $a) {
                $date = $a->{$col};
                $days = (int) $today->diffInDays($date, false);
                $milestone = collect(self::MILESTONES)->filter(fn ($m) => $days <= $m)->min() ?? 0;
                $when = $days > 0 ? 'expires in '.$days.' '.str('day')->plural($days) : ($days === 0 ? 'expires today' : 'expired '.abs($days).' '.str('day')->plural(abs($days)).' ago');
                $out[] = [
                    'key' => "{$type}:{$a->id}:{$date->toDateString()}:{$milestone}",
                    'category' => 'expiry',
                    'tone' => $days <= 0 ? 'rose' : ($days <= 7 ? 'amber' : 'sky'),
                    'icon' => 'shield',
                    'title' => "{$label} {$when} – {$a->asset_code}",
                    'detail' => $a->name.match ($type) { 'insurance' => $a->insurance_policy_number ? ' · policy '.$a->insurance_policy_number : '', 'amc' => $a->amc_vendor ? ' · '.$a->amc_vendor : '', default => '' },
                    'date' => $date->toDateString(),
                    'days' => $days,
                    'url' => route('assets.show', $a->id),
                    'roles' => null,
                ];
            }
        }

        return $out;
    }

    public function pm(Carbon $today): array
    {
        $out = [];
        $pms = PmSchedule::with('asset:id,asset_code,name,asset_status_id')
            ->where('is_active', true)->whereNotNull('next_due_date')->whereHas('asset')
            ->orderBy('next_due_date')->get();
        foreach ($pms as $pm) {
            $days = (int) $today->diffInDays($pm->next_due_date, false);
            if ($days > max(0, (int) $pm->alert_days_before)) {
                continue;
            }
            $state = $days < 0 ? 'overdue' : 'due';
            $out[] = [
                'key' => "pm:{$pm->id}:{$pm->next_due_date->toDateString()}:{$state}",
                'category' => 'pm',
                'tone' => $state === 'overdue' ? 'rose' : 'amber',
                'icon' => 'calendar-check',
                'title' => ($state === 'overdue' ? 'PM overdue by '.abs($days).' '.str('day')->plural(abs($days)) : ($days === 0 ? 'PM due today' : 'PM due in '.$days.' '.str('day')->plural($days))).' – '.$pm->title,
                'detail' => ($pm->asset?->asset_code ?? '').' '.($pm->asset?->name ?? '').' · due '.$pm->next_due_date->format('d M Y'),
                'date' => $pm->next_due_date->toDateString(),
                'days' => $days,
                'url' => route('pm-schedules.index', ['view' => $state === 'overdue' ? 'overdue' : 'due']),
                'roles' => null,
            ];
        }

        return $out;
    }
}
