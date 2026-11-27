<?php

namespace App\Http\Controllers;

use App\Models\AssetImport;
use App\Services\Import\AssetRegisterImporter;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Opening fixed-asset register import: template → upload & preview → commit (all-or-nothing). Company admin only. */
class AssetImportController extends Controller
{
    public function __construct(private AssetRegisterImporter $importer) {}

    public function index()
    {
        return view('assets.import.index', [
            'columns' => AssetRegisterImporter::COLUMNS,
            'recent' => AssetImport::with('user:id,name')->latest()->limit(10)->get(['id', 'filename', 'status', 'total_rows', 'error_rows', 'total_cost', 'user_id', 'created_at', 'committed_at']),
        ]);
    }

    public function template()
    {
        $book = $this->importer->template();
        $name = Str::slug((Tenant::company()?->code ?? 'assetpulse').' opening asset register template').'.xlsx';

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function upload(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:xlsx,xls,csv,txt']], ['file.mimes' => 'Upload an Excel (.xlsx / .xls) or CSV file.']);
        $import = $this->importer->preview($request->file('file'));

        return redirect()->route('assets.import.show', $import);
    }

    public function show(Request $request, AssetImport $import)
    {
        $rows = collect($import->rows ?? []);
        if ($request->query('filter') === 'errors') {
            $rows = $rows->filter(fn ($r) => ! empty($r['errors']));
        }

        return view('assets.import.show', ['import' => $import, 'rows' => $rows->values(), 'filter' => $request->query('filter')]);
    }

    public function commit(AssetImport $import)
    {
        $n = $this->importer->commit($import);

        return redirect()->route('assets.index', ['sort' => 'asset_code'])->with('success', "{$n} assets imported from {$import->filename}.");
    }

    public function discard(AssetImport $import)
    {
        abort_unless($import->status === 'previewed', 422, 'Only a previewed import can be discarded.');
        $import->update(['status' => 'discarded', 'rows' => null]);

        return redirect()->route('assets.import.index')->with('success', 'Import discarded – nothing was added.');
    }
}
