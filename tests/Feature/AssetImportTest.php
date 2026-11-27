<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetImport;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\Scopes\CompanyScope;
use App\Models\User;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Opening register import: template, preview + validation, all-or-nothing commit, tenant isolation, roles. */
class AssetImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        auth()->logout();
        $this->admin = User::where('email', 'admin@precisionpolymers.in')->firstOrFail();
    }

    private function csv(array $rows): UploadedFile
    {
        $head = ['Asset code', 'Asset name *', 'Category *', 'Location', 'Put-to-use date *', 'Cost (₹) *', 'Salvage value (₹)', 'Useful life (years)', 'Method', 'Opening balance date', 'Opening acc. depreciation (₹)', 'Shift', 'AMC expiry'];
        $lines = array_map(fn ($r) => implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', $r)), array_merge([$head], $rows));

        return UploadedFile::fake()->createWithContent('register.csv', implode("\n", $lines));
    }

    private function masters(): array
    {
        return Tenant::run($this->admin->company_id, fn () => [AssetCategory::orderBy('code')->first(), Location::orderBy('code')->first()]);
    }

    private function assetCount(): int
    {
        return Asset::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)->count();
    }

    public function test_template_downloads_as_xlsx(): void
    {
        $this->actingAs($this->admin)->get(route('assets.import.template'))
            ->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->actingAs($this->admin)->get(route('assets.import.index'))->assertOk()->assertSee('Download template');
    }

    public function test_valid_file_previews_and_commits_all_rows(): void
    {
        [$cat, $loc] = $this->masters();
        $before = $this->assetCount();
        $file = $this->csv([
            ['OPN-0001', 'Legacy press 100T', $cat->code, $loc->code, '01-06-2018', '12,50,000', '62500', '15', 'SLM', '31-03-2026', '600000', 'double', '31-12-2026'],
            ['', 'Legacy compressor', $cat->name, $loc->name, '2019-04-15', '450000', '', '', '', '', '', '', ''],
        ]);
        $this->actingAs($this->admin)->post(route('assets.import.upload'), ['file' => $file])->assertRedirect();
        $import = AssetImport::withoutGlobalScope(CompanyScope::class)->latest('id')->firstOrFail();
        $this->assertSame(2, $import->total_rows);
        $this->assertSame(0, $import->error_rows);
        $this->assertEquals(1700000, (float) $import->total_cost);
        $this->assertSame($before, $this->assetCount(), 'preview must not write assets');

        $this->actingAs($this->admin)->get(route('assets.import.show', $import))->assertOk()->assertSee('Legacy press 100T')->assertSee('Commit 2 assets');
        $this->actingAs($this->admin)->post(route('assets.import.commit', $import))->assertRedirect(route('assets.index', ['sort' => 'asset_code']));

        $this->assertSame($before + 2, $this->assetCount());
        $a = Asset::withoutGlobalScope(CompanyScope::class)->where('asset_code', 'OPN-0001')->firstOrFail();
        $this->assertEquals(600000, (float) $a->accumulated_depreciation);
        $this->assertEquals(650000, (float) $a->current_book_value);
        $this->assertSame('double', $a->shift_basis);
        $this->assertSame('2026-03-31', $a->opening_balance_date->toDateString());
        $this->assertSame('2026-12-31', $a->amc_expiry_date->toDateString());
        $b = Asset::withoutGlobalScope(CompanyScope::class)->where('name', 'Legacy compressor')->firstOrFail();
        $this->assertStringStartsWith(strtoupper($cat->asset_code_prefix), $b->asset_code, 'blank code is auto-numbered');
        $this->assertEquals(round(450000 * $cat->residual_value_percent / 100, 2), (float) $b->residual_value, 'salvage defaults to category %');
        $this->assertSame('committed', $import->fresh()->status);
        $this->assertTrue(AuditLog::withoutGlobalScope(CompanyScope::class)->where('event', 'imported')->where('auditable_id', $import->id)->exists());

        // A committed import cannot be committed twice
        $this->actingAs($this->admin)->post(route('assets.import.commit', $import))->assertSessionHasErrors('import');
        $this->assertSame($before + 2, $this->assetCount());
    }

    public function test_row_errors_are_reported_and_nothing_is_imported(): void
    {
        [$cat, $loc] = $this->masters();
        $existing = Asset::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)->value('asset_code');
        $before = $this->assetCount();
        $file = $this->csv([
            ['NEW-1', 'Good row', $cat->code, $loc->code, '01-04-2020', '100000', '', '', '', '', '', '', ''],
            [$existing, 'Duplicate code', $cat->code, '', '01-04-2020', '100000', '', '', '', '', '', '', ''],
            ['', 'Bad category', 'NOPE', 'Mars', '31-02-2020', 'abc', '', '', 'XYZ', '', '5000', 'quad', ''],
            ['', 'Too much dep', $cat->code, '', '01-04-2020', '1000', '0', '', '', '31-03-2026', '5000', '', ''],
        ]);
        $this->actingAs($this->admin)->post(route('assets.import.upload'), ['file' => $file]);
        $import = AssetImport::withoutGlobalScope(CompanyScope::class)->latest('id')->firstOrFail();
        $this->assertSame(4, $import->total_rows);
        $this->assertSame(3, $import->error_rows);
        $errors = collect($import->rows)->pluck('errors')->flatten()->implode(' | ');
        foreach (['already exists', 'Unknown category', 'Unknown location', 'not a valid date', 'not a number', 'Unknown depreciation method', 'single, double or triple', 'exceeds the depreciable amount', 'Opening balance date is required'] as $needle) {
            $this->assertStringContainsString($needle, $errors);
        }
        $this->actingAs($this->admin)->get(route('assets.import.show', [$import, 'filter' => 'errors']))->assertOk()->assertSee('Upload corrected file')->assertDontSee('Commit 1 assets');
        $this->actingAs($this->admin)->post(route('assets.import.commit', $import))->assertSessionHasErrors('import');
        $this->assertSame($before, $this->assetCount(), 'all-or-nothing: the valid row is not imported either');
    }

    public function test_missing_required_columns_are_rejected(): void
    {
        $file = UploadedFile::fake()->createWithContent('x.csv', "Name,Foo\nA,B\n");
        $this->actingAs($this->admin)->post(route('assets.import.upload'), ['file' => $file])->assertSessionHasErrors('file');
    }

    public function test_import_is_tenant_scoped_and_admin_only(): void
    {
        [$cat] = $this->masters();
        $this->actingAs($this->admin)->post(route('assets.import.upload'), ['file' => $this->csv([['', 'X', $cat->code, '', '01-04-2020', '1000', '', '', '', '', '', '', '']])]);
        $import = AssetImport::withoutGlobalScope(CompanyScope::class)->latest('id')->firstOrFail();

        $acme = User::where('email', 'admin@acme.test')->firstOrFail();
        $this->actingAs($acme)->get(route('assets.import.show', $import))->assertNotFound();
        $this->actingAs($acme)->post(route('assets.import.commit', $import))->assertNotFound();
        // Category codes of another company are unknown
        $this->actingAs($acme)->post(route('assets.import.upload'), ['file' => $this->csv([['', 'X', $cat->code, '', '01-04-2020', '1000', '', '', '', '', '', '', '']])]);
        $acmeImport = AssetImport::withoutGlobalScope(CompanyScope::class)->latest('id')->firstOrFail();
        $this->assertSame($acme->company_id, $acmeImport->company_id);
        $this->assertSame(1, $acmeImport->error_rows);

        $manager = User::where('email', 'assets@precisionpolymers.in')->firstOrFail();
        $this->actingAs($manager)->get(route('assets.import.index'))->assertForbidden();
        $viewer = User::where('email', 'auditor@precisionpolymers.in')->firstOrFail();
        $this->actingAs($viewer)->post(route('assets.import.upload'), ['file' => $this->csv([])])->assertForbidden();
    }
}
