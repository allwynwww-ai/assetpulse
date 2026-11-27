<?php

namespace App\Http\Controllers;

use App\Models\AssetCategory;
use App\Models\DepreciationRun;
use App\Models\FinancialYear;
use App\Services\Accounting\JournalExporter;
use App\Support\Tenant;
use Illuminate\Http\Request;

/** Journal export to Tally (XML) / CSV for a date range or one depreciation run, plus ledger mapping settings. */
class JournalExportController extends Controller
{
    public function __construct(private JournalExporter $exp) {}

    private function range(Request $request): array
    {
        $fy = FinancialYear::where('start_date', '<=', now())->where('end_date', '>=', now())->first();
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'sources' => ['nullable', 'array'], 'sources.*' => ['in:'.implode(',', array_keys(JournalExporter::SOURCES))],
        ]);
        $from = $data['from'] ?? ($fy?->start_date?->toDateString() ?? now()->startOfYear()->toDateString());
        $to = $data['to'] ?? now()->toDateString();
        $sources = $data['sources'] ?? array_keys(JournalExporter::SOURCES);

        return [$from, $to, $sources];
    }

    public function index(Request $request)
    {
        [$from, $to, $sources] = $this->range($request);
        $vouchers = $this->exp->vouchers($from, $to, $sources);

        return view('journal.index', [
            'from' => $from, 'to' => $to, 'sources' => $sources, 'vouchers' => $vouchers,
            'ledgers' => $this->exp->ledgersUsed($vouchers), 'settings' => $this->exp->settings(),
            'totals' => ['debit' => $vouchers->sum('debit'), 'credit' => $vouchers->sum('credit'), 'unbalanced' => $vouchers->where('balanced', false)->count()],
        ]);
    }

    public function download(Request $request, string $format)
    {
        abort_unless(in_array($format, ['xml', 'csv'], true), 404);
        [$from, $to, $sources] = $this->range($request);
        $vouchers = $this->exp->vouchers($from, $to, $sources);
        $name = 'journals-'.str_replace('-', '', $from).'-'.str_replace('-', '', $to);
        $this->exp->audit('Journal export '.$from.' to '.$to.' ('.strtoupper($format).')', ['from' => $from, 'to' => $to, 'sources' => $sources, 'vouchers' => $vouchers->count(), 'format' => $format]);

        return $this->send($vouchers, $format, $name);
    }

    public function run(DepreciationRun $run, string $format)
    {
        abort_unless(in_array($format, ['xml', 'csv'], true), 404);
        abort_unless(in_array($run->status, ['posted', 'finalized'], true), 422, 'Only posted or finalised runs can be exported.');
        $v = $this->exp->runVoucher($run);
        $vouchers = collect($v ? [$v] : []);
        $this->exp->audit('Journal export '.$run->run_number.' ('.strtoupper($format).')', ['run' => $run->run_number, 'vouchers' => $vouchers->count(), 'format' => $format]);

        return $this->send($vouchers, $format, 'journal-'.str_replace('/', '-', $run->run_number));
    }

    private function send($vouchers, string $format, string $name)
    {
        $body = $format === 'xml' ? $this->exp->toXml($vouchers) : $this->exp->toCsv($vouchers);

        return response($body, 200, [
            'Content-Type' => $format === 'xml' ? 'application/xml; charset=UTF-8' : 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'.'.$format.'"',
        ]);
    }

    public function ledgers()
    {
        return view('journal.ledgers', [
            'settings' => $this->exp->settings(),
            'categories' => AssetCategory::orderBy('code')->get(),
        ]);
    }

    public function saveLedgers(Request $request)
    {
        $rules = ['use_vendor_ledgers' => ['boolean'], 'categories' => ['nullable', 'array']];
        foreach (array_keys(JournalExporter::LABELS) as $k) {
            $rules[$k] = ['nullable', 'string', 'max:100'];
        }
        $data = $request->validate($rules + ['categories.*.*' => ['nullable', 'string', 'max:100']]);
        $validCats = AssetCategory::pluck('id')->all();
        $cats = [];
        foreach (($data['categories'] ?? []) as $id => $row) {
            if (! in_array((int) $id, $validCats, true)) {
                continue;
            }
            $row = array_filter(array_intersect_key(array_map(fn ($v) => trim((string) $v), (array) $row), JournalExporter::CATEGORY_LEDGERS), fn ($v) => $v !== '');
            if ($row) {
                $cats[(int) $id] = $row;
            }
        }
        $settings = [];
        foreach (array_keys(JournalExporter::LABELS) as $k) {
            $settings[$k] = trim((string) ($data[$k] ?? '')) ?: JournalExporter::DEFAULTS[$k];
        }
        $settings['use_vendor_ledgers'] = $request->boolean('use_vendor_ledgers');
        $settings['categories'] = $cats;
        $company = \App\Models\Company::findOrFail(Tenant::id());
        $company->tally_settings = $settings;
        $company->save();

        return redirect()->route('journal.ledgers')->with('success', 'Ledger mapping saved.');
    }
}
