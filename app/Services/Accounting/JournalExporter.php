<?php

namespace App\Services\Accounting;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetDisposal;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\DepreciationEntry;
use App\Models\DepreciationRun;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

/**
 * Builds double-entry journal vouchers for the books of account and renders them as
 * TallyPrime import XML (ENVELOPE / IMPORTDATA / VOUCHER, voucher type Journal) or a flat CSV.
 *
 * Sources: posted / finalised depreciation runs (Dr expense, Cr accumulated depreciation per category),
 * completed disposals (asset, accumulated depreciation, proceeds, costs, profit / loss) and
 * capitalisations (Dr asset, Cr vendor / capital creditors). Opening-balance (taken-over) assets are not
 * re-journalised. Ledger names: per-company mapping -> category GL code -> default name.
 */
class JournalExporter
{
    public const SOURCES = ['depreciation' => 'Depreciation runs', 'disposals' => 'Disposals (profit / loss)', 'additions' => 'Capitalisation / additions'];

    public const DEFAULTS = [
        'voucher_type' => 'Journal',
        'depreciation_expense' => 'Depreciation',
        'accumulated_depreciation' => 'Accumulated Depreciation',
        'fixed_assets' => 'Fixed Assets',
        'capital_creditors' => 'Capital Creditors',
        'use_vendor_ledgers' => true,
        'sale_proceeds' => 'Fixed Asset Sale Receivable',
        'disposal_expenses' => 'Disposal Expenses Payable',
        'profit_on_sale' => 'Profit on Sale of Fixed Assets',
        'loss_on_sale' => 'Loss on Sale of Fixed Assets',
    ];

    public const LABELS = [
        'voucher_type' => 'Voucher type (as in Tally)',
        'depreciation_expense' => 'Depreciation expense (default)',
        'accumulated_depreciation' => 'Accumulated depreciation (default)',
        'fixed_assets' => 'Fixed asset (default)',
        'capital_creditors' => 'Capital creditors (when no vendor)',
        'sale_proceeds' => 'Sale proceeds receivable / bank',
        'disposal_expenses' => 'Disposal expenses payable',
        'profit_on_sale' => 'Profit on sale (income)',
        'loss_on_sale' => 'Loss on sale (expense)',
    ];

    /** category field => [GL column on the category, default key] */
    public const CATEGORY_LEDGERS = [
        'asset' => ['gl_asset_account', 'fixed_assets', 'Asset ledger'],
        'accumulated' => ['gl_accumulated_depreciation_account', 'accumulated_depreciation', 'Accumulated depreciation'],
        'expense' => ['gl_depreciation_expense_account', 'depreciation_expense', 'Depreciation expense'],
    ];

    private ?array $settings = null;
    private array $categories = [];

    public function settings(?Company $company = null): array
    {
        if ($this->settings === null || $company) {
            $company ??= Company::find(Tenant::id()); // fresh: Tenant::company() is memoised
            $saved = $company?->tally_settings ?? [];
            $this->settings = array_merge(self::DEFAULTS, array_filter($saved, fn ($v) => $v !== null && $v !== ''));
            $this->settings['categories'] = $saved['categories'] ?? [];
        }

        return $this->settings;
    }

    /** Effective ledger for a category + role ('asset' | 'accumulated' | 'expense'). */
    public function categoryLedger(?int $categoryId, string $role): string
    {
        $s = $this->settings();
        [$glCol, $defKey] = self::CATEGORY_LEDGERS[$role];
        $mapped = trim((string) ($s['categories'][$categoryId][$role] ?? ''));
        if ($mapped !== '') {
            return $mapped;
        }
        $cat = $categoryId ? ($this->categories[$categoryId] ??= AssetCategory::withTrashed()->find($categoryId)) : null;
        $gl = trim((string) ($cat?->{$glCol} ?? ''));

        return $gl !== '' ? $gl : $s[$defKey];
    }

    /** All vouchers dated in [from, to] for the chosen sources, oldest first. */
    public function vouchers(string $from, string $to, array $sources = ['depreciation', 'disposals', 'additions']): Collection
    {
        $from = CarbonImmutable::parse($from)->startOfDay();
        $to = CarbonImmutable::parse($to)->endOfDay();
        $out = collect();
        if (in_array('depreciation', $sources, true)) {
            DepreciationRun::whereIn('status', ['posted', 'finalized'])
                ->whereBetween('period_end', [$from->toDateString(), $to->toDateString()])
                ->orderBy('period_end')->orderBy('id')->get()
                ->each(function ($run) use ($out) { if ($v = $this->runVoucher($run)) { $out->push($v); } });
        }
        if (in_array('disposals', $sources, true)) {
            AssetDisposal::with(['asset' => fn ($q) => $q->withTrashed()])->whereIn('status', ['approved', 'completed'])
                ->whereBetween('disposal_date', [$from->toDateString(), $to->toDateString()])
                ->orderBy('disposal_date')->orderBy('id')->get()
                ->each(fn ($d) => $out->push($this->disposalVoucher($d)));
        }
        if (in_array('additions', $sources, true)) {
            Asset::with('vendor')->whereNull('opening_balance_date')->where('original_cost', '>', 0)
                ->whereBetween('capitalization_date', [$from->toDateString(), $to->toDateString()])
                ->orderBy('capitalization_date')->orderBy('id')->get()
                ->each(fn ($a) => $out->push($this->additionVoucher($a)));
        }

        return $out->sortBy(fn ($v) => $v['date']->format('Ymd').$v['number'])->values();
    }

    /** One journal per depreciation run: Dr expense / Cr accumulated depreciation, summarised by ledger. */
    public function runVoucher(DepreciationRun $run): ?array
    {
        $rows = DepreciationEntry::query()->where('depreciation_run_id', $run->id)
            ->selectRaw('asset_category_id, SUM(depreciation_amount) as amt')->groupBy('asset_category_id')->get();
        $lines = [];
        foreach ($rows as $r) {
            $amt = round((float) $r->amt, 2);
            if (abs($amt) < 0.005) {
                continue;
            }
            $lines[] = $this->line($this->categoryLedger($r->asset_category_id, 'expense'), $amt);
            $lines[] = $this->line($this->categoryLedger($r->asset_category_id, 'accumulated'), -$amt);
        }
        if (! $lines) {
            return null;
        }

        return $this->voucher('depreciation', $run->period_end, $run->run_number,
            ($run->run_type === 'disposal' ? 'Depreciation up to disposal' : 'Depreciation').' for '.$run->period_label.' ('.$run->run_number.', '.$run->total_assets.' assets) – AssetPulse',
            $lines, route('depreciation.show', $run));
    }

    public function disposalVoucher(AssetDisposal $d): array
    {
        $asset = $d->asset;
        $cat = $asset?->asset_category_id;
        $s = $this->settings();
        $gross = round((float) $d->gross_block_at_disposal, 2);
        $acc = round((float) $d->accumulated_depreciation_at_disposal, 2);
        $sale = round((float) $d->sale_value, 2);
        $cost = round((float) $d->disposal_cost, 2);
        $pl = round($sale - $cost - ($gross - $acc), 2);
        $lines = [];
        $lines[] = $this->line($this->categoryLedger($cat, 'accumulated'), $acc);
        $lines[] = $this->line($s['sale_proceeds'], $sale);
        if ($pl < 0) {
            $lines[] = $this->line($s['loss_on_sale'], -$pl);
        }
        $lines[] = $this->line($this->categoryLedger($cat, 'asset'), -$gross);
        $lines[] = $this->line($s['disposal_expenses'], -$cost);
        if ($pl > 0) {
            $lines[] = $this->line($s['profit_on_sale'], -$pl);
        }
        $lines = array_values(array_filter($lines, fn ($l) => abs($l['amount']) >= 0.005));
        $type = AssetDisposal::TYPES[$d->disposal_type] ?? $d->disposal_type;

        return $this->voucher('disposal', $d->disposal_date, $d->disposal_number,
            $type.' of '.($asset ? $asset->asset_code.' '.$asset->name : 'asset').($d->buyer_name ? ' to '.$d->buyer_name : '')
            .($d->sale_invoice_number ? ', inv '.$d->sale_invoice_number : '').' – '.($pl >= 0 ? 'profit ' : 'loss ').number_format(abs($pl), 2, '.', '').' – AssetPulse',
            $lines, route('disposals.show', $d));
    }

    public function additionVoucher(Asset $a): array
    {
        $s = $this->settings();
        $cost = round((float) $a->original_cost, 2);
        $credit = ($s['use_vendor_ledgers'] ?? true) && $a->vendor ? $a->vendor->name : $s['capital_creditors'];

        return $this->voucher('addition', $a->capitalization_date, $a->asset_code,
            'Capitalisation of '.$a->asset_code.' '.$a->name.($a->invoice_number ? ', inv '.$a->invoice_number : '').' – AssetPulse',
            [$this->line($this->categoryLedger($a->asset_category_id, 'asset'), $cost), $this->line($credit, -$cost)],
            route('assets.show', $a));
    }

    /** amount > 0 = debit, < 0 = credit. */
    private function line(string $ledger, float $amount): array
    {
        return ['ledger' => $ledger, 'amount' => round($amount, 2)];
    }

    private function voucher(string $source, $date, string $number, string $narration, array $lines, ?string $url): array
    {
        // Merge duplicate ledgers on the same side so Tally shows one line per ledger
        $merged = [];
        foreach ($lines as $l) {
            $k = $l['ledger'].'|'.($l['amount'] >= 0 ? 'D' : 'C');
            $merged[$k] = ['ledger' => $l['ledger'], 'amount' => round(($merged[$k]['amount'] ?? 0) + $l['amount'], 2)];
        }
        $lines = array_values($merged);
        usort($lines, fn ($a, $b) => ($b['amount'] >= 0) <=> ($a['amount'] >= 0));
        $dr = round(array_sum(array_map(fn ($l) => max($l['amount'], 0), $lines)), 2);
        $cr = round(-array_sum(array_map(fn ($l) => min($l['amount'], 0), $lines)), 2);

        return ['source' => $source, 'date' => CarbonImmutable::parse($date), 'number' => $number, 'narration' => $narration,
            'lines' => $lines, 'debit' => $dr, 'credit' => $cr, 'balanced' => abs($dr - $cr) < 0.01, 'url' => $url];
    }

    public function toXml(Collection $vouchers, ?Company $company = null): string
    {
        $company ??= Company::find(Tenant::id());
        $s = $this->settings();
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $type = $e($s['voucher_type']);
        $x = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<ENVELOPE>\n <HEADER>\n  <TALLYREQUEST>Import Data</TALLYREQUEST>\n </HEADER>\n <BODY>\n  <IMPORTDATA>\n"
            ."   <REQUESTDESC>\n    <REPORTNAME>Vouchers</REPORTNAME>\n    <STATICVARIABLES>\n     <SVCURRENTCOMPANY>".$e($company?->legal_name ?: $company?->name)."</SVCURRENTCOMPANY>\n    </STATICVARIABLES>\n   </REQUESTDESC>\n"
            ."   <REQUESTDATA>\n";
        foreach ($vouchers as $v) {
            $x .= "    <TALLYMESSAGE xmlns:UDF=\"TallyUDF\">\n     <VOUCHER VCHTYPE=\"{$type}\" ACTION=\"Create\" OBJVIEW=\"Accounting Voucher View\">\n"
                .'      <DATE>'.$v['date']->format('Ymd')."</DATE>\n      <EFFECTIVEDATE>".$v['date']->format('Ymd')."</EFFECTIVEDATE>\n"
                ."      <VOUCHERTYPENAME>{$type}</VOUCHERTYPENAME>\n      <VOUCHERNUMBER>".$e($v['number'])."</VOUCHERNUMBER>\n"
                .'      <REFERENCE>'.$e($v['number'])."</REFERENCE>\n      <NARRATION>".$e($v['narration'])."</NARRATION>\n      <PERSISTEDVIEW>Accounting Voucher View</PERSISTEDVIEW>\n";
            foreach ($v['lines'] as $l) {
                $isDr = $l['amount'] >= 0;
                // Tally convention: debit = negative amount with ISDEEMEDPOSITIVE Yes; credit = positive amount
                $x .= "      <ALLLEDGERENTRIES.LIST>\n       <LEDGERNAME>".$e($l['ledger'])."</LEDGERNAME>\n"
                    .'       <ISDEEMEDPOSITIVE>'.($isDr ? 'Yes' : 'No')."</ISDEEMEDPOSITIVE>\n"
                    .'       <AMOUNT>'.number_format(-$l['amount'], 2, '.', '')."</AMOUNT>\n      </ALLLEDGERENTRIES.LIST>\n";
            }
            $x .= "     </VOUCHER>\n    </TALLYMESSAGE>\n";
        }

        return $x."   </REQUESTDATA>\n  </IMPORTDATA>\n </BODY>\n</ENVELOPE>\n";
    }

    public function toCsv(Collection $vouchers): string
    {
        $h = fopen('php://temp', 'r+');
        fputcsv($h, ['Date', 'Voucher type', 'Voucher no', 'Source', 'Ledger', 'Debit', 'Credit', 'Narration'], escape: '');
        $type = $this->settings()['voucher_type'];
        foreach ($vouchers as $v) {
            foreach ($v['lines'] as $l) {
                fputcsv($h, [$v['date']->format('d-m-Y'), $type, $v['number'], $v['source'], $l['ledger'],
                    $l['amount'] >= 0 ? number_format($l['amount'], 2, '.', '') : '',
                    $l['amount'] < 0 ? number_format(-$l['amount'], 2, '.', '') : '', $v['narration']], escape: '');
            }
        }
        rewind($h);

        return stream_get_contents($h);
    }

    /** Ledger names used by these vouchers – the user must have these ledgers in Tally before importing. */
    public function ledgersUsed(Collection $vouchers): array
    {
        return $vouchers->flatMap(fn ($v) => array_column($v['lines'], 'ledger'))->unique()->sort()->values()->all();
    }

    public function audit(string $label, array $values): void
    {
        AuditLog::create([
            'company_id' => Tenant::id(), 'user_id' => Auth::id(), 'user_name' => Auth::user()?->name ?? 'system',
            'event' => 'exported', 'auditable_type' => Company::class, 'auditable_id' => Tenant::id(),
            'auditable_label' => mb_substr($label, 0, 250), 'new_values' => $values,
            'url' => mb_substr(Request::fullUrl(), 0, 2000), 'ip_address' => Request::ip(),
            'user_agent' => mb_substr((string) Request::userAgent(), 0, 500),
        ]);
    }
}
