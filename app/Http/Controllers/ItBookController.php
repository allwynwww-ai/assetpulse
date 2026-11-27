<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\ItBlockYear;
use App\Services\IncomeTax\ItBookService;
use App\Support\Tenant;
use Illuminate\Http\Request;

/** Income-tax block-of-assets book: block-wise WDV per FY, per-asset IT book, compute & save, tax rate. */
class ItBookController extends Controller
{
    public function __construct(private ItBookService $svc) {}

    private function fy(Request $request): ?FinancialYear
    {
        return ($request->filled('fy') ? FinancialYear::find($request->fy) : null)
            ?? FinancialYear::where('end_date', '<', now()->toDateString())->orderByDesc('end_date')->first() // last completed FY (tax audit year)
            ?? FinancialYear::current() ?? FinancialYear::orderByDesc('start_date')->first();
    }

    public function index(Request $request)
    {
        $fy = $this->fy($request);
        $calc = $fy ? $this->svc->calculate($fy) : ['years' => [], 'warnings' => []];
        $year = $fy ? ($calc['years'][$fy->id] ?? ['blocks' => [], 'assets' => []]) : ['blocks' => [], 'assets' => []];
        $stored = $fy ? ItBlockYear::where('financial_year_id', $fy->id)->with('block')->get()->keyBy('it_block_id') : collect();
        $savedAt = $stored->max('computed_at');
        // Saved figures differ from a fresh calculation → the register changed since it was computed
        $stale = $stored->isNotEmpty() && collect($year['blocks'])->contains(fn ($b, $bid) => ! isset($stored[$bid])
            || abs((float) $stored[$bid]->closing_wdv - $b['closing_wdv']) > 0.01 || abs((float) $stored[$bid]->total_dep - $b['total_dep']) > 0.01);

        return view('it-book.index', [
            'fy' => $fy, 'years' => FinancialYear::orderByDesc('start_date')->get(['id', 'name']),
            'blocks' => $year['blocks'], 'assets' => collect($year['assets'])->sortBy('asset_code')->values(), 'warnings' => $calc['warnings'],
            'saved' => $stored->isNotEmpty(), 'savedAt' => $savedAt, 'stale' => $stale,
            'deferred' => $fy ? $this->svc->deferredTax($fy) : null, 'company' => Company::find(Tenant::id()),
        ]);
    }

    public function compute(Request $request)
    {
        $fy = FinancialYear::findOrFail($request->validate(['fy' => ['required', 'integer']])['fy']);
        $calc = $this->svc->compute($fy);
        $y = $calc['years'][$fy->id] ?? ['blocks' => []];
        AuditLog::create([
            'company_id' => Tenant::id(), 'user_id' => $request->user()->id, 'user_name' => $request->user()->name, 'event' => 'it_computed',
            'auditable_type' => FinancialYear::class, 'auditable_id' => $fy->id, 'auditable_label' => 'Income-tax depreciation '.$fy->name,
            'new_values' => ['years' => count($calc['years']), 'total_dep' => round(array_sum(array_column($y['blocks'], 'total_dep')), 2), 'closing_wdv' => round(array_sum(array_column($y['blocks'], 'closing_wdv')), 2)],
            'url' => mb_substr($request->fullUrl(), 0, 2000), 'ip_address' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
        ]);

        return redirect()->route('it-book.index', ['fy' => $fy->id])->with('success', 'Income-tax depreciation computed and saved for '.count($calc['years']).' financial year(s) up to '.$fy->name.' – total '.inr(array_sum(array_column($y['blocks'], 'total_dep'))).'.');
    }

    public function settings(Request $request)
    {
        $data = $request->validate(['it_tax_rate' => ['required', 'numeric', 'min:0', 'max:100']]);
        $c = Company::findOrFail(Tenant::id());
        $c->forceFill(['it_tax_rate' => $data['it_tax_rate']])->save();

        return back()->with('success', 'Tax rate for deferred tax set to '.rtrim(rtrim(number_format((float) $data['it_tax_rate'], 3), '0'), '.').'%.');
    }
}
