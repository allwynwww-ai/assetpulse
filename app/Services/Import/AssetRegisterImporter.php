<?php

namespace App\Services\Import;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetImport;
use App\Models\AssetStatus;
use App\Models\AuditLog;
use App\Models\CostCenter;
use App\Models\Department;
use App\Models\DepreciationMethod;
use App\Models\Location;
use App\Models\Vendor;
use App\Services\AssetCodeGenerator;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Opening fixed-asset register import (takeover balances).
 *
 *  1. template()  – downloadable .xlsx with headers, an example row and a "Lists" sheet of valid masters.
 *  2. preview()   – parses .xlsx / .xls / .csv, validates every row against the tenant's masters and
 *                   stores the result in asset_imports (nothing touches the register yet).
 *  3. commit()    – re-validates and creates every asset inside ONE transaction: any error rolls back all.
 */
class AssetRegisterImporter
{
    public const MAX_ROWS = 5000;

    /** key => [header label, required, help] – the order is the template column order. */
    public const COLUMNS = [
        'asset_code' => ['Asset code', false, 'Leave blank to auto-number from the category prefix'],
        'name' => ['Asset name', true, 'Description of the asset'],
        'category' => ['Category', true, 'Category code or name (see Lists sheet)'],
        'location' => ['Location', false, 'Location code or name'],
        'department' => ['Department', false, 'Department code or name'],
        'cost_center' => ['Cost center', false, 'Cost center code or name'],
        'vendor' => ['Vendor', false, 'Vendor code or name'],
        'custodian' => ['Custodian', false, 'Person responsible'],
        'purchase_date' => ['Purchase date', false, 'DD-MM-YYYY'],
        'put_to_use_date' => ['Put-to-use date', true, 'DD-MM-YYYY – depreciation starts here'],
        'invoice_number' => ['Invoice no.', false, ''],
        'invoice_date' => ['Invoice date', false, 'DD-MM-YYYY'],
        'cost' => ['Cost (₹)', true, 'Original cost / gross block'],
        'salvage' => ['Salvage value (₹)', false, 'Blank = category residual %'],
        'useful_life_years' => ['Useful life (years)', false, 'Blank = category default'],
        'useful_life_months' => ['+ months', false, '0-11'],
        'method' => ['Method', false, 'SLM / WDV / UOP – blank = category default'],
        'opening_balance_date' => ['Opening balance date', false, 'Takeover date, e.g. 31-03-2026. Required if opening acc. dep. > 0'],
        'opening_accumulated_depreciation' => ['Opening acc. depreciation (₹)', false, 'Accumulated depreciation up to the opening balance date'],
        'shift' => ['Shift', false, 'single / double / triple – blank = run parameter'],
        'serial_number' => ['Serial no.', false, ''],
        'manufacturer' => ['Manufacturer', false, ''],
        'model' => ['Model', false, ''],
        'quantity' => ['Quantity', false, 'Default 1'],
        'warranty_expiry_date' => ['Warranty expiry', false, 'DD-MM-YYYY'],
        'insurance_policy_number' => ['Insurance policy', false, ''],
        'insurance_expiry_date' => ['Insurance expiry', false, 'DD-MM-YYYY'],
        'amc_vendor' => ['AMC vendor', false, ''],
        'amc_expiry_date' => ['AMC expiry', false, 'DD-MM-YYYY'],
        'notes' => ['Notes', false, ''],
    ];

    public const SHIFTS = ['single', 'double', 'triple'];

    public function __construct(private AssetCodeGenerator $codes) {}

    // ------------------------------------------------------------------ template

    public function template(): Spreadsheet
    {
        $book = new Spreadsheet;
        $ws = $book->getActiveSheet()->setTitle('Assets');
        $c = 1;
        foreach (self::COLUMNS as [$label, $req, $help]) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
            $ws->setCellValue("{$col}1", $label.($req ? ' *' : ''));
            $ws->getColumnDimension($col)->setWidth(max(14, mb_strlen($label) + 4));
            if ($help) {
                $ws->getComment("{$col}1")->getText()->createTextRun($help);
            }
            $c++;
        }
        $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count(self::COLUMNS));
        $ws->getStyle("A1:{$last}1")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $ws->getStyle("A1:{$last}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1D4ED8');
        $ws->freezePane('C2');

        $cat = AssetCategory::orderBy('code')->first();
        $loc = Location::orderBy('code')->first();
        $fyStart = Carbon::create(now()->month >= 4 ? now()->year : now()->year - 1, 4, 1);
        $example = [
            'asset_code' => '', 'name' => 'Example – Injection Moulding Machine 250T (delete this row)', 'category' => $cat?->code ?? 'PM',
            'location' => $loc?->code ?? '', 'department' => '', 'cost_center' => '', 'vendor' => '', 'custodian' => 'Shop-floor in-charge',
            'purchase_date' => '10-05-2019', 'put_to_use_date' => '01-06-2019', 'invoice_number' => 'INV/19/221', 'invoice_date' => '10-05-2019',
            'cost' => 4500000, 'salvage' => 225000, 'useful_life_years' => 15, 'useful_life_months' => 0, 'method' => 'SLM',
            'opening_balance_date' => $fyStart->copy()->subDay()->format('d-m-Y'), 'opening_accumulated_depreciation' => 1910000, 'shift' => 'double',
            'serial_number' => 'IMM-250-7781', 'manufacturer' => 'Milacron', 'model' => 'Magna T 250', 'quantity' => 1,
            'warranty_expiry_date' => '', 'insurance_policy_number' => 'FIRE/2026/1182', 'insurance_expiry_date' => $fyStart->copy()->addYear()->subDay()->format('d-m-Y'),
            'amc_vendor' => '', 'amc_expiry_date' => '', 'notes' => '',
        ];
        $ws->fromArray([array_values($example)], null, 'A2', true);

        // Lists sheet: valid master codes for this company
        $lists = $book->createSheet()->setTitle('Lists');
        $groups = [
            'Categories' => AssetCategory::orderBy('code')->get(['code', 'name']),
            'Locations' => Location::orderBy('code')->get(['code', 'name']),
            'Departments' => Department::orderBy('code')->get(['code', 'name']),
            'Cost centers' => CostCenter::orderBy('code')->get(['code', 'name']),
            'Vendors' => Vendor::orderBy('code')->get(['code', 'name']),
        ];
        $c = 1;
        foreach ($groups as $title => $rows) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
            $col2 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1);
            $lists->setCellValue("{$col}1", $title.' – code')->setCellValue("{$col2}1", 'Name');
            $lists->getStyle("{$col}1:{$col2}1")->getFont()->setBold(true);
            $r = 2;
            foreach ($rows as $row) {
                $lists->setCellValueExplicit("{$col}{$r}", $row->code, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING)->setCellValue("{$col2}{$r}", $row->name);
                $r++;
            }
            $lists->getColumnDimension($col)->setWidth(16);
            $lists->getColumnDimension($col2)->setWidth(34);
            $c += 3;
        }
        // Drop-downs for method and shift on the first 2,000 rows
        $methodCol = $this->colLetter('method');
        $shiftCol = $this->colLetter('shift');
        foreach ([[$methodCol, '"SLM,WDV,UOP"'], [$shiftCol, '"single,double,triple"']] as [$col, $list]) {
            $dv = $ws->getCell("{$col}2")->getDataValidation();
            $dv->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)->setFormula1($list);
            $ws->setDataValidation("{$col}2:{$col}2001", clone $dv);
        }
        $book->setActiveSheetIndex(0);

        return $book;
    }

    private function colLetter(string $key): string
    {
        return \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(array_search($key, array_keys(self::COLUMNS), true) + 1);
    }

    // ------------------------------------------------------------------ parse + validate

    /** Parse an uploaded file and store the validated preview. */
    public function preview(UploadedFile $file): AssetImport
    {
        $rows = $this->parse($file->getRealPath(), strtolower($file->getClientOriginalExtension()));
        $validated = $this->validateRows($rows);

        return AssetImport::create([
            'user_id' => Auth::id(),
            'filename' => mb_substr($file->getClientOriginalName(), 0, 250),
            'status' => 'previewed',
        ] + $this->summary($validated));
    }

    private function summary(array $validated): array
    {
        $ok = array_filter($validated, fn ($r) => empty($r['errors']));

        return [
            'rows' => $validated,
            'total_rows' => count($validated),
            'error_rows' => count($validated) - count($ok),
            'total_cost' => round(array_sum(array_map(fn ($r) => (float) ($r['data']['original_cost'] ?? 0), $ok)), 2),
            'total_opening_acc' => round(array_sum(array_map(fn ($r) => (float) ($r['data']['opening_accumulated_depreciation'] ?? 0), $ok)), 2),
        ];
    }

    /** @return array<int, array{line:int, raw:array}> */
    public function parse(string $path, string $ext = 'xlsx'): array
    {
        try {
            $reader = match ($ext) {
                'csv', 'txt' => (new \PhpOffice\PhpSpreadsheet\Reader\Csv)->setInputEncoding('UTF-8'),
                default => IOFactory::createReaderForFile($path),
            };
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($path)->getSheet(0);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['file' => 'Could not read the file. Upload the .xlsx template (or a .csv saved from it).']);
        }
        $data = $sheet->toArray(null, true, false, false);
        if (! $data) {
            throw ValidationException::withMessages(['file' => 'The file is empty.']);
        }

        // Map header labels (with or without " *", any case) to keys
        $lookup = [];
        foreach (self::COLUMNS as $key => [$label]) {
            $lookup[$this->norm($label)] = $key;
            $lookup[$this->norm($key)] = $key;
        }
        $lookup += ['salvagevalue' => 'salvage', 'residualvalue' => 'salvage', 'puttousedate' => 'put_to_use_date', 'capitalizationdate' => 'put_to_use_date', 'capitalisationdate' => 'put_to_use_date', 'originalcost' => 'cost', 'openingaccumulateddepreciation' => 'opening_accumulated_depreciation'];
        $map = [];
        foreach (array_shift($data) as $i => $h) {
            $k = $lookup[$this->norm((string) $h)] ?? null;
            if ($k && ! in_array($k, $map, true)) {
                $map[$i] = $k;
            }
        }
        $missing = array_diff(['name', 'category', 'put_to_use_date', 'cost'], $map);
        if ($missing) {
            throw ValidationException::withMessages(['file' => 'Missing required column(s): '.collect($missing)->map(fn ($k) => self::COLUMNS[$k][0])->implode(', ').'. Use the template headers.']);
        }

        $out = [];
        foreach ($data as $n => $cells) {
            $raw = [];
            foreach ($map as $i => $key) {
                $v = $cells[$i] ?? null;
                $raw[$key] = is_string($v) ? trim($v) : $v;
            }
            if (collect($raw)->filter(fn ($v) => $v !== null && $v !== '')->isEmpty()) {
                continue; // blank line
            }
            if (is_string($raw['name'] ?? null) && str_starts_with($raw['name'], 'Example –')) {
                continue; // template example row
            }
            $out[] = ['line' => $n + 2, 'raw' => $raw];
        }
        if (! $out) {
            throw ValidationException::withMessages(['file' => 'No asset rows found below the header.']);
        }
        if (count($out) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'Up to '.number_format(self::MAX_ROWS).' rows per file – split the register into smaller files.']);
        }

        return $out;
    }

    private function norm(string $s): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(str_replace(['₹', '*'], '', $s)));
    }

    /** Validate parsed rows against the tenant's masters. Returns rows with 'data' (asset attributes) and 'errors'. */
    public function validateRows(array $rows): array
    {
        $index = fn ($items) => $items->flatMap(fn ($m) => [mb_strtolower($m->code) => $m, mb_strtolower($m->name) => $m])->all();
        $cats = $index(AssetCategory::with('depreciationMethod:id,code')->get());
        $locs = $index(Location::get(['id', 'code', 'name']));
        $depts = $index(Department::get(['id', 'code', 'name']));
        $ccs = $index(CostCenter::get(['id', 'code', 'name']));
        $vendors = $index(Vendor::get(['id', 'code', 'name']));
        $methods = DepreciationMethod::get(['id', 'code'])->keyBy(fn ($m) => strtoupper($m->code));
        $existing = Asset::withTrashed()->pluck('asset_code')->map(fn ($c) => strtoupper($c))->flip();
        $seen = [];
        $today = now()->endOfDay();

        foreach ($rows as &$row) {
            $r = $row['raw'];
            $e = [];
            $d = [];
            $str = fn ($k, $max = 255) => ($v = trim((string) ($r[$k] ?? ''))) === '' ? null : mb_substr($v, 0, $max);

            $d['name'] = $str('name');
            if (! $d['name']) {
                $e[] = 'Asset name is required.';
            }

            $code = $str('asset_code', 40);
            if ($code) {
                $code = strtoupper($code);
                if (! preg_match('/^[A-Z0-9\-\/_.]+$/', $code)) {
                    $e[] = "Asset code “{$code}” may only contain letters, digits, - / _ .";
                } elseif (isset($existing[$code])) {
                    $e[] = "Asset code {$code} already exists in the register.";
                } elseif (isset($seen[$code])) {
                    $e[] = "Asset code {$code} is repeated in the file (row {$seen[$code]}).";
                }
                $seen[$code] = $row['line'];
            }
            $d['asset_code'] = $code;

            $cat = ($k = $str('category')) ? ($cats[mb_strtolower($k)] ?? null) : null;
            if (! $k) {
                $e[] = 'Category is required.';
            } elseif (! $cat) {
                $e[] = "Unknown category “{$k}”.";
            }
            $d['asset_category_id'] = $cat?->id;

            foreach ([['location', $locs, 'location_id', 'location'], ['department', $depts, 'department_id', 'department'], ['cost_center', $ccs, 'cost_center_id', 'cost center'], ['vendor', $vendors, 'vendor_id', 'vendor']] as [$key, $set, $col, $label]) {
                $v = $str($key);
                $m = $v ? ($set[mb_strtolower($v)] ?? null) : null;
                if ($v && ! $m) {
                    $e[] = "Unknown {$label} “{$v}”.";
                }
                $d[$col] = $m?->id;
            }
            $d['custodian'] = $str('custodian');

            $date = function (string $key, string $label, bool $required = false) use ($r, &$e) {
                $v = $r[$key] ?? null;
                if ($v === null || $v === '') {
                    if ($required) {
                        $e[] = "{$label} is required.";
                    }

                    return null;
                }
                $parsed = self::parseDate($v);
                if (! $parsed) {
                    $e[] = "{$label} “{$v}” is not a valid date (use DD-MM-YYYY).";
                }

                return $parsed?->toDateString();
            };
            $d['purchase_date'] = $date('purchase_date', 'Purchase date');
            $d['capitalization_date'] = $date('put_to_use_date', 'Put-to-use date', true);
            $d['invoice_date'] = $date('invoice_date', 'Invoice date');
            $d['opening_balance_date'] = $date('opening_balance_date', 'Opening balance date');
            $d['warranty_expiry_date'] = $date('warranty_expiry_date', 'Warranty expiry');
            $d['insurance_expiry_date'] = $date('insurance_expiry_date', 'Insurance expiry');
            $d['amc_expiry_date'] = $date('amc_expiry_date', 'AMC expiry');
            if ($d['capitalization_date'] && Carbon::parse($d['capitalization_date'])->gt($today)) {
                $e[] = 'Put-to-use date cannot be in the future.';
            }
            if ($d['purchase_date'] && $d['capitalization_date'] && $d['purchase_date'] > $d['capitalization_date']) {
                $e[] = 'Purchase date is after the put-to-use date.';
            }

            $num = function (string $key, string $label) use ($r, &$e) {
                $v = $r[$key] ?? null;
                if ($v === null || $v === '') {
                    return null;
                }
                $n = self::parseNumber($v);
                if ($n === null) {
                    $e[] = "{$label} “{$v}” is not a number.";
                } elseif ($n < 0) {
                    $e[] = "{$label} cannot be negative.";
                }

                return $n;
            };
            $cost = $num('cost', 'Cost');
            if ($cost === null && ($r['cost'] ?? '') === '') {
                $e[] = 'Cost is required.';
            } elseif ($cost !== null && $cost <= 0) {
                $e[] = 'Cost must be more than zero.';
            } elseif ($cost !== null && $cost > 9999999999999) {
                $e[] = 'Cost is too large.';
            }
            $d['original_cost'] = $cost !== null ? round($cost, 2) : null;

            $salvage = $num('salvage', 'Salvage value');
            if ($salvage === null && $cat && $cost) {
                $salvage = round($cost * (float) $cat->residual_value_percent / 100, 2);
            }
            if ($salvage !== null && $cost && $salvage >= $cost) {
                $e[] = 'Salvage value must be less than cost.';
            }
            $d['residual_value'] = $salvage ?? 0;

            $years = $num('useful_life_years', 'Useful life (years)');
            $months = $num('useful_life_months', 'Useful life months');
            if ($years === null && $months === null && $cat) {
                $years = $cat->useful_life_years;
                $months = $cat->useful_life_months;
            }
            if ($months !== null && $months > 11) {
                $e[] = 'Useful life months must be 0–11.';
            }
            if ($years !== null && $years > 100) {
                $e[] = 'Useful life cannot exceed 100 years.';
            }
            $d['useful_life_years'] = (int) ($years ?? 0);
            $d['useful_life_months'] = (int) ($months ?? 0);
            if ($d['useful_life_years'] * 12 + $d['useful_life_months'] <= 0 && $cat) {
                $e[] = 'Useful life is required (the category has none either).';
            }

            $m = strtoupper((string) $str('method', 10));
            $method = $m !== '' ? ($methods[$m] ?? null) : ($cat?->depreciation_method_id ? $methods->firstWhere('id', $cat->depreciation_method_id) : null);
            if ($m !== '' && ! $method) {
                $e[] = "Unknown depreciation method “{$m}” (use SLM, WDV or UOP).";
            }
            $d['depreciation_method_id'] = $method?->id;
            $d['wdv_rate'] = ($method?->code === 'WDV' && $cat?->wdv_rate !== null) ? (float) $cat->wdv_rate : null;
            if ($method?->code === 'WDV' && ! $cat?->wdv_rate && $d['useful_life_years'] > 0) {
                $d['wdv_rate'] = AssetCategory::computeWdvRate($d['useful_life_years'] + $d['useful_life_months'] / 12, $cost ? ($d['residual_value'] / $cost * 100) : 5);
            }
            if ($method?->code === 'UOP') {
                $e[] = 'Units-of-production assets need lifetime units – add them one by one from the asset form.';
            }

            $acc = $num('opening_accumulated_depreciation', 'Opening accumulated depreciation') ?? 0;
            if ($acc > 0 && ! $d['opening_balance_date']) {
                $e[] = 'Opening balance date is required when opening accumulated depreciation is given.';
            }
            if ($cost && $acc > round($cost - (float) $d['residual_value'], 2) + 0.01) {
                $e[] = 'Opening accumulated depreciation exceeds the depreciable amount (cost − salvage).';
            }
            if ($d['opening_balance_date'] && $d['capitalization_date'] && $d['opening_balance_date'] < $d['capitalization_date']) {
                $e[] = 'Opening balance date is before the put-to-use date.';
            }
            if ($d['opening_balance_date'] && Carbon::parse($d['opening_balance_date'])->gt($today)) {
                $e[] = 'Opening balance date cannot be in the future.';
            }
            $d['opening_accumulated_depreciation'] = round($acc, 2);

            $shift = strtolower((string) $str('shift', 10));
            if ($shift !== '' && ! in_array($shift, self::SHIFTS, true)) {
                $e[] = "Shift “{$shift}” must be single, double or triple.";
            }
            $d['shift_basis'] = $shift !== '' && in_array($shift, self::SHIFTS, true) ? $shift : null;

            $qty = $num('quantity', 'Quantity');
            if ($qty !== null && ($qty < 1 || floor($qty) != $qty)) {
                $e[] = 'Quantity must be a whole number of at least 1.';
            }
            $d['quantity'] = (int) ($qty ?: 1);
            foreach (['invoice_number' => 60, 'serial_number' => 100, 'manufacturer' => 255, 'model' => 255, 'insurance_policy_number' => 60, 'amc_vendor' => 255, 'notes' => 2000] as $k => $max) {
                $d[$k] = $str($k, $max);
            }

            $row['data'] = $d;
            $row['errors'] = $e;
            $row['category_label'] = $cat ? $cat->code.' – '.$cat->name : ($r['category'] ?? null);
            $row['location_label'] = $d['location_id'] ? collect($locs)->firstWhere('id', $d['location_id'])?->name : null;
        }

        return $rows;
    }

    // ------------------------------------------------------------------ commit

    /** All-or-nothing: creates every asset in one transaction or none at all. */
    public function commit(AssetImport $import): int
    {
        if ($import->status !== 'previewed') {
            throw ValidationException::withMessages(['import' => 'This import has already been '.$import->status.'.']);
        }
        // Masters or codes may have changed since the preview – validate again.
        $rows = $this->validateRows(array_map(fn ($r) => ['line' => $r['line'], 'raw' => $r['raw']], $import->rows ?? []));
        $bad = array_filter($rows, fn ($r) => ! empty($r['errors']));
        if ($bad) {
            $import->update($this->summary($rows));
            throw ValidationException::withMessages(['import' => count($bad).' row(s) have errors. Fix the file and upload it again – nothing was imported.']);
        }

        return DB::transaction(function () use ($import, $rows) {
            $active = AssetStatus::idFor(AssetStatus::ACTIVE);
            $cats = AssetCategory::get()->keyBy('id');
            $uid = Auth::id();
            foreach ($rows as $row) {
                $d = $row['data'];
                $d['asset_code'] = $d['asset_code'] ?: $this->codes->next($cats[$d['asset_category_id']]);
                $asset = new Asset($d + ['asset_status_id' => $active, 'unit_of_measure' => 'Nos']);
                $asset->created_by = $asset->updated_by = $uid;
                $asset->save();
            }
            $import->forceFill(['status' => 'committed', 'committed_at' => now()] + $this->summary($rows))->save();

            AuditLog::create([
                'company_id' => Tenant::id(),
                'user_id' => $uid,
                'user_name' => Auth::user()?->name ?? 'system',
                'event' => 'imported',
                'auditable_type' => AssetImport::class,
                'auditable_id' => $import->id,
                'auditable_label' => mb_substr('Opening register import '.$import->filename, 0, 250),
                'new_values' => ['file' => $import->filename, 'assets' => count($rows), 'total_cost' => (float) $import->total_cost, 'opening_accumulated_depreciation' => (float) $import->total_opening_acc],
                'url' => app()->runningInConsole() ? 'console' : mb_substr(Request::fullUrl(), 0, 2000),
                'ip_address' => app()->runningInConsole() ? null : Request::ip(),
                'user_agent' => app()->runningInConsole() ? null : mb_substr((string) Request::userAgent(), 0, 500),
            ]);

            return count($rows);
        });
    }

    // ------------------------------------------------------------------ helpers

    public static function parseDate($v): ?Carbon
    {
        if ($v instanceof \DateTimeInterface) {
            return Carbon::instance($v)->startOfDay();
        }
        if (is_numeric($v)) {
            $f = (float) $v;
            if ($f > 20000 && $f < 80000) { // Excel serial (1954–2119)
                return Carbon::instance(ExcelDate::excelToDateTimeObject($f))->startOfDay();
            }

            return null;
        }
        $s = trim((string) $v);
        foreach (['d-m-Y', 'd/m/Y', 'd.m.Y', 'Y-m-d', 'd-M-Y', 'd M Y', 'd-M-y', 'd/m/y', 'd-m-y'] as $f) {
            try {
                $d = Carbon::createFromFormat('!'.$f, $s);
                if ($d && $d->format($f) === $s || $d && strtolower($d->format($f)) === strtolower($s)) {
                    return $d->startOfDay();
                }
            } catch (\Throwable) {
            }
        }

        return null;
    }

    public static function parseNumber($v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $s = str_replace([',', '₹', ' ', 'Rs.', 'Rs', 'INR'], '', trim((string) $v));
        if (preg_match('/^\((.*)\)$/', $s, $m)) {
            $s = '-'.$m[1];
        }

        return is_numeric($s) ? (float) $s : null;
    }
}
