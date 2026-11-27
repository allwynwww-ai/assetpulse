<?php

namespace App\Services\IncomeTax;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetDisposal;
use App\Models\Company;
use App\Models\DepreciationEntry;
use App\Models\FinancialYear;
use App\Models\ItAssetEntry;
use App\Models\ItBlock;
use App\Models\ItBlockYear;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Income-tax depreciation on the block-of-assets basis (s.32, s.43(6), s.50; Rule 5 / Appendix I), separate from the
 * Companies Act book. Computed for every financial year from the first one in the system up to the target year:
 *
 *   WDV before dep = opening WDV + additions − sale proceeds of assets of the block sold in the year
 *   Normal dep     = rate × (opening + additions used ≥ 180 days − sales) + ½ rate × additions used < 180 days
 *                    (sales first reduce the full-rate part)
 *   Additional dep = 20% of the cost of new eligible plant & machinery (10% if used < 180 days, the other 10%
 *                    carried to the next year – s.32(1)(iia) proviso), capped at the WDV
 *   Block negative → short-term capital gain (s.50(1)); block ceases with WDV left → short-term capital loss (s.50(2))
 *
 * Block figures are statutory. The per-asset IT book allocates each block's normal depreciation to the assets
 * remaining in it (pro-rata to rate × asset WDV basis); additional depreciation is asset-specific.
 */
class ItBookService
{
    /** Asset's opening tax WDV the first time it is seen (taken-over assets / assets before the first FY). */
    private function initialWdv(Asset $a): float
    {
        return $a->it_opening_wdv !== null ? (float) $a->it_opening_wdv : max(0, round((float) $a->original_cost - (float) $a->opening_accumulated_depreciation, 2));
    }

    private function years(FinancialYear $target)
    {
        return FinancialYear::where('start_date', '<=', $target->start_date)->orderBy('start_date')->get();
    }

    /** Pure computation: [fyId => ['fy' => FY, 'blocks' => [blockId => row], 'assets' => [assetId => row]], 'warnings' => [...]] */
    public function calculate(FinancialYear $target): array
    {
        $blocks = ItBlock::orderBy('code')->get()->keyBy('id');
        $catBlock = AssetCategory::withTrashed()->pluck('it_block_id', 'id');
        $assets = Asset::query()->where('original_cost', '>', 0)->whereNotNull('capitalization_date')->orderBy('capitalization_date')->orderBy('id')
            ->get(['id', 'asset_code', 'name', 'asset_category_id', 'it_block_id', 'it_additional_eligible', 'it_opening_wdv', 'original_cost',
                'opening_accumulated_depreciation', 'opening_balance_date', 'capitalization_date']);
        $disposals = AssetDisposal::whereIn('status', ['approved', 'completed'])->get(['asset_id', 'disposal_date', 'sale_value'])->keyBy('asset_id');
        $warnings = [];
        $unmapped = $assets->filter(fn ($a) => ! ($a->it_block_id ?: ($catBlock[$a->asset_category_id] ?? null)));
        if ($unmapped->isNotEmpty()) {
            $warnings[] = $unmapped->count().' asset(s) have no IT block (set one on the asset category): '.$unmapped->take(5)->pluck('asset_code')->implode(', ').($unmapped->count() > 5 ? ', …' : '');
        }

        $state = [];        // assetId => ['wdv', 'carry', 'acc']
        $prevBlock = [];    // blockId => row of previous year
        $out = [];
        foreach ($this->years($target) as $fy) {
            $S = $fy->start_date->copy()->startOfDay();
            $E = $fy->end_date->copy()->startOfDay();
            $yb = [];
            $ya = [];
            foreach ($blocks as $bid => $b) {
                $r = (float) $b->rate;
                $rows = [];
                foreach ($assets as $a) {
                    if (($a->it_block_id ?: ($catBlock[$a->asset_category_id] ?? null)) != $bid || $a->capitalization_date->gt($E)) {
                        continue;
                    }
                    $d = $disposals[$a->id] ?? null;
                    if ($d && $d->disposal_date->lt($S)) {
                        continue;
                    }
                    $isAdd = $a->capitalization_date->gte($S) && ! $a->opening_balance_date;
                    $opening = $isAdd ? 0.0 : ($state[$a->id]['wdv'] ?? $this->initialWdv($a));
                    $days = $isAdd ? (int) $a->capitalization_date->diffInDays($E) + 1 : null;
                    $sold = $d && $d->disposal_date->lte($E);
                    $eligible = $isAdd && ($a->it_additional_eligible ?? $b->additional_eligible);
                    $rows[$a->id] = ['asset' => $a, 'opening' => $opening, 'addition' => $isAdd ? (float) $a->original_cost : 0.0,
                        'half' => $isAdd && $days < 180, 'days' => $days, 'sold' => $sold, 'sale' => $sold ? (float) $d->sale_value : 0.0,
                        'eligible' => $eligible, 'bf' => $state[$a->id]['carry'] ?? 0.0, 'acc' => $state[$a->id]['acc'] ?? 0.0,
                        'taken_over_in_year' => ! $isAdd && ! isset($state[$a->id]) && $a->capitalization_date->gte($S)];
                }
                $prev = $prevBlock[$bid] ?? null;
                if (! $rows && ! $prev) {
                    continue;
                }
                $opening = $prev ? $prev['closing_wdv'] : round(array_sum(array_column($rows, 'opening')), 2);
                // assets entering via takeover in this year (no prior state) add their opening WDV to the block
                if ($prev) {
                    foreach ($rows as $row) {
                        if ($row['taken_over_in_year'] || (! isset($state[$row['asset']->id]) && $row['addition'] == 0)) {
                            $opening += $row['opening'];
                        }
                    }
                }
                $addFull = round(array_sum(array_map(fn ($x) => $x['half'] ? 0 : $x['addition'], $rows)), 2);
                $addHalf = round(array_sum(array_map(fn ($x) => $x['half'] ? $x['addition'] : 0, $rows)), 2);
                $sales = round(array_sum(array_column($rows, 'sale')), 2);
                $before = round($opening + $addFull + $addHalf - $sales, 2);
                $remaining = array_filter($rows, fn ($x) => ! $x['sold']);
                $bf = round(array_sum(array_map(fn ($x) => $x['sold'] ? 0 : $x['bf'], $rows)), 2);
                $normal = $additional = $carry = $stcg = 0.0;
                $note = null;
                if ($before < 0) {
                    $stcg = -$before;
                    $note = 'Sale proceeds exceed the block WDV: short-term capital gain u/s 50(1); WDV nil, no depreciation.';
                } elseif (! $remaining && $rows && $before > 0) {
                    $stcg = -$before;
                    $note = 'Block ceased (all assets sold): short-term capital loss u/s 50(2); no depreciation.';
                } elseif ($before > 0) {
                    $fullBase = $opening + $addFull - $sales;
                    $halfBase = $addHalf;
                    if ($fullBase < 0) {
                        $halfBase += $fullBase;
                        $fullBase = 0;
                    }
                    $normal = round($fullBase * $r / 100 + $halfBase * $r / 200, 2);
                    foreach ($remaining as $id => $x) {
                        if ($x['eligible']) {
                            $rows[$id]['add_now'] = round($x['addition'] * ($x['half'] ? 0.10 : 0.20), 2);
                            $rows[$id]['carry_out'] = $x['half'] ? round($x['addition'] * 0.10, 2) : 0.0;
                        }
                    }
                    $additional = round(array_sum(array_map(fn ($x) => $x['add_now'] ?? 0, $rows)) + $bf, 2);
                    $carry = round(array_sum(array_map(fn ($x) => $x['carry_out'] ?? 0, $rows)), 2);
                    if ($normal + $additional > $before) {
                        $additional = max(0, round($before - $normal, 2));
                        $note = 'Additional depreciation restricted to the WDV of the block.';
                    }
                }
                $before = max(0, $before);
                $closing = $stcg != 0 ? 0.0 : round($before - $normal - $additional, 2);

                // ---- per-asset allocation
                $basis = [];
                foreach ($remaining as $id => $x) {
                    $basis[$id] = ($x['opening'] + ($x['half'] ? 0 : $x['addition'])) * $r / 100 + ($x['half'] ? $x['addition'] * $r / 200 : 0);
                }
                $basisSum = array_sum($basis);
                $addWanted = array_sum(array_map(fn ($x) => ($x['add_now'] ?? 0) + ($x['sold'] ? 0 : $x['bf']), $rows));
                $addScale = $addWanted > 0 ? $additional / $addWanted : 0;
                $allocN = 0.0;
                $ids = array_keys($basis);
                foreach ($rows as $id => $x) {
                    $n = 0.0;
                    if (! $x['sold'] && $basisSum > 0) {
                        $n = $id === end($ids) ? round($normal - $allocN, 2) : round($normal * $basis[$id] / $basisSum, 2);
                        $allocN += $n;
                    }
                    $ad = $x['sold'] ? 0.0 : round((($x['add_now'] ?? 0) + $x['bf']) * $addScale, 2);
                    $cl = $x['sold'] ? 0.0 : max(0, round($x['opening'] + $x['addition'] - $n - $ad, 2));
                    $acc = round($x['acc'] + $n + $ad, 2);
                    $co = $x['sold'] || $stcg != 0 ? 0.0 : ($x['carry_out'] ?? 0.0);
                    $ya[$id] = ['asset_id' => $id, 'asset_code' => $x['asset']->asset_code, 'name' => $x['asset']->name, 'it_block_id' => $bid,
                        'opening_wdv' => round($x['opening'], 2), 'addition' => $x['addition'], 'put_to_use_date' => $x['addition'] ? $x['asset']->capitalization_date->toDateString() : null,
                        'days' => $x['days'], 'half_rate' => $x['half'], 'sale_proceeds' => $x['sale'], 'normal_dep' => $n, 'additional_dep' => $ad,
                        'additional_carried_forward' => $co, 'closing_wdv' => $cl, 'accumulated_dep' => $acc, 'eligible' => (bool) $x['eligible']];
                    $state[$id] = ['wdv' => $cl, 'carry' => $co, 'acc' => $acc];
                }
                $yb[$bid] = ['it_block_id' => $bid, 'code' => $b->code, 'name' => $b->name, 'rate' => $r,
                    'opening_wdv' => round($opening, 2), 'additions_full' => $addFull, 'additions_half' => $addHalf, 'sale_proceeds' => $sales,
                    'wdv_before_dep' => $before, 'normal_dep' => $normal, 'additional_dep' => $additional, 'additional_brought_forward' => $bf,
                    'additional_carried_forward' => $stcg != 0 ? 0.0 : $carry, 'total_dep' => round($normal + $additional, 2), 'closing_wdv' => $closing,
                    'stcg' => round($stcg, 2), 'assets' => count($rows), 'note' => $note];
                $prevBlock[$bid] = $yb[$bid];
            }
            $out[$fy->id] = ['fy' => $fy, 'blocks' => $yb, 'assets' => $ya];
        }

        return ['years' => $out, 'warnings' => $warnings];
    }

    /** Compute and store every year up to $target (and any later year already stored), then refresh each asset's IT columns. */
    public function compute(FinancialYear $target): array
    {
        $latest = ItBlockYear::join('financial_years as f', 'f.id', '=', 'it_block_years.financial_year_id')->max('f.start_date');
        if ($latest && Carbon::parse($latest)->gt($target->start_date)) {
            $target = FinancialYear::where('start_date', $latest)->first() ?? $target;
        }
        $calc = $this->calculate($target);

        DB::transaction(function () use ($calc) {
            $fyIds = array_keys($calc['years']);
            ItBlockYear::whereIn('financial_year_id', $fyIds)->forceDelete();
            ItAssetEntry::whereIn('financial_year_id', $fyIds)->forceDelete();
            foreach ($calc['years'] as $fyId => $y) {
                foreach ($y['blocks'] as $b) {
                    ItBlockYear::create(collect($b)->only(['it_block_id', 'rate', 'opening_wdv', 'additions_full', 'additions_half', 'sale_proceeds', 'wdv_before_dep',
                        'normal_dep', 'additional_dep', 'additional_brought_forward', 'additional_carried_forward', 'total_dep', 'closing_wdv', 'stcg'])->all()
                        + ['financial_year_id' => $fyId, 'details' => ['assets' => $b['assets'], 'note' => $b['note']], 'computed_by' => Auth::id(), 'computed_at' => now()]);
                }
                foreach ($y['assets'] as $a) {
                    ItAssetEntry::create(collect($a)->only(['asset_id', 'it_block_id', 'opening_wdv', 'addition', 'put_to_use_date', 'half_rate', 'sale_proceeds',
                        'normal_dep', 'additional_dep', 'additional_carried_forward', 'closing_wdv', 'accumulated_dep'])->all() + ['financial_year_id' => $fyId]);
                }
            }
            // The asset's running IT book = its latest entry (Companies Act columns are never touched)
            $last = [];
            foreach ($calc['years'] as $y) {
                foreach ($y['assets'] as $id => $a) {
                    $last[$id] = $a;
                }
            }
            foreach ($last as $id => $a) {
                Asset::whereKey($id)->update(['it_accumulated_depreciation' => $a['accumulated_dep'], 'it_wdv' => $a['closing_wdv']]);
            }
        });

        return $calc;
    }

    /** Book (Companies Act) NBV vs tax WDV by block at the start and end of the year, for deferred tax. */
    public function deferredTax(FinancialYear $fy): array
    {
        $calc = $this->calculate($fy);
        $year = $calc['years'][$fy->id] ?? ['blocks' => []];
        $prevYear = collect($calc['years'])->filter(fn ($y) => $y['fy']->end_date->lt($fy->start_date))->last();
        $rate = (float) (Company::find(Tenant::id())?->it_tax_rate ?? 25.168);
        $catBlock = AssetCategory::withTrashed()->pluck('it_block_id', 'id');
        $book = fn (string $asOf) => $this->bookNbvByBlock($asOf, $catBlock);
        $open = $book($fy->start_date->copy()->subDay()->toDateString());
        $close = $book($fy->end_date->toDateString());
        $rows = [];
        foreach ($year['blocks'] as $bid => $b) {
            $taxOpen = (float) $b['opening_wdv'];
            $taxClose = (float) $b['closing_wdv'];
            $bo = round($open[$bid] ?? 0, 2);
            $bc = round($close[$bid] ?? 0, 2);
            $rows[] = ['block' => $b['name'].' @ '.rtrim(rtrim(number_format($b['rate'], 2), '0'), '.').'%',
                'book_open' => $bo, 'tax_open' => $taxOpen, 'diff_open' => round($bo - $taxOpen, 2), 'dt_open' => round(($bo - $taxOpen) * $rate / 100, 2),
                'book_close' => $bc, 'tax_close' => $taxClose, 'diff_close' => round($bc - $taxClose, 2), 'dt_close' => round(($bc - $taxClose) * $rate / 100, 2)];
        }
        foreach ($rows as &$r) {
            $r['movement'] = round($r['dt_close'] - $r['dt_open'], 2);
        }

        return ['rows' => $rows, 'rate' => $rate, 'warnings' => $calc['warnings'], 'unmapped_book' => round(($close[0] ?? 0), 2)];
    }

    /** Companies Act NBV of assets held at $asOf, keyed by IT block id (0 = not mapped). */
    private function bookNbvByBlock(string $asOf, $catBlock): array
    {
        $disp = AssetDisposal::whereIn('status', ['approved', 'completed'])->pluck('disposal_date', 'asset_id');
        $dep = DepreciationEntry::where('period_end', '<=', $asOf)->groupBy('asset_id')->selectRaw('asset_id, SUM(depreciation_amount) s')->pluck('s', 'asset_id');
        $out = [];
        Asset::query()->where('original_cost', '>', 0)->whereNotNull('capitalization_date')->where('capitalization_date', '<=', $asOf)
            ->get(['id', 'asset_category_id', 'it_block_id', 'original_cost', 'opening_accumulated_depreciation', 'opening_balance_date'])
            ->each(function ($a) use (&$out, $disp, $dep, $asOf, $catBlock) {
                if (isset($disp[$a->id]) && Carbon::parse($disp[$a->id])->toDateString() <= $asOf) {
                    return;
                }
                $acc = ($a->opening_balance_date && $a->opening_balance_date->toDateString() <= $asOf ? (float) $a->opening_accumulated_depreciation : 0) + (float) ($dep[$a->id] ?? 0);
                $bid = (int) ($a->it_block_id ?: ($catBlock[$a->asset_category_id] ?? 0));
                $out[$bid] = ($out[$bid] ?? 0) + (float) $a->original_cost - $acc;
            });

        return $out;
    }
}
