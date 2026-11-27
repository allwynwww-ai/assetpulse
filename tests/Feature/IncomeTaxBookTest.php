<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetDisposal;
use App\Models\DepreciationEntry;
use App\Models\FinancialYear;
use App\Models\ItAssetEntry;
use App\Models\ItBlock;
use App\Models\ItBlockYear;
use App\Models\Scopes\CompanyScope;
use App\Models\User;
use App\Services\IncomeTax\ItBookService;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Income-tax block of assets: WDV maths, half rate, additional depreciation + carry forward, s.50 STCG, separation from the CA book, reports, roles, isolation. */
class IncomeTaxBookTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $cid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        auth()->logout();
        $this->admin = User::where('email', 'admin@precisionpolymers.in')->firstOrFail();
        $this->cid = $this->admin->company_id;
    }

    private function fy(string $name): FinancialYear
    {
        return FinancialYear::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->cid)->where('name', $name)->firstOrFail();
    }

    /** A controlled block: takeover asset (tax WDV 10 L), a ≥180-day addition (2 L) and a <180-day addition (1 L), all eligible. */
    private function scenario(): array
    {
        return Tenant::run($this->cid, function () {
            $block = ItBlock::create(['code' => 'TST15', 'name' => 'Test P&M', 'rate' => 15, 'additional_eligible' => true]);
            $tmpl = Asset::where('asset_code', 'like', 'IMM-%')->orderBy('id')->firstOrFail();
            $cat = AssetCategory::findOrFail($tmpl->asset_category_id)->replicate(['it_block_id']);
            $cat->code = 'TSTC';
            $cat->asset_code_prefix = 'TST';
            $cat->it_block_id = $block->id;
            $cat->save();
            $mk = function (string $code, array $attrs) use ($tmpl, $cat) {
                $a = $tmpl->replicate(['it_block_id', 'it_additional_eligible', 'it_opening_wdv', 'it_wdv']);
                $a->forceFill(['asset_code' => $code, 'name' => 'IT test '.$code, 'asset_category_id' => $cat->id, 'opening_balance_date' => null,
                    'opening_accumulated_depreciation' => 0, 'accumulated_depreciation' => 0, 'it_accumulated_depreciation' => 0] + $attrs)->saveQuietly();

                return $a;
            };
            $a = $mk('TST-0001', ['original_cost' => 2000000, 'capitalization_date' => '2020-01-01', 'opening_balance_date' => '2024-03-31', 'opening_accumulated_depreciation' => 600000, 'it_opening_wdv' => 1000000]);
            $b = $mk('TST-0002', ['original_cost' => 200000, 'capitalization_date' => '2024-06-15']);  // 290 days in FY 24-25
            $c = $mk('TST-0003', ['original_cost' => 100000, 'capitalization_date' => '2025-01-10']);  // 81 days → half rate
            DepreciationEntry::whereIn('asset_id', [$a->id, $b->id, $c->id])->forceDelete();

            return [$block, $a, $b, $c];
        });
    }

    public function test_block_wdv_half_rate_and_additional_depreciation_with_carry_forward(): void
    {
        [$block, $a, $b, $c] = $this->scenario();
        $calc = Tenant::run($this->cid, fn () => app(ItBookService::class)->calculate($this->fy('FY 2025-26')));
        $y1 = $calc['years'][$this->fy('FY 2024-25')->id]['blocks'][$block->id];
        $this->assertEqualsWithDelta(1000000, $y1['opening_wdv'], 0.01);
        $this->assertEqualsWithDelta(200000, $y1['additions_full'], 0.01);
        $this->assertEqualsWithDelta(100000, $y1['additions_half'], 0.01);
        $this->assertEqualsWithDelta(187500, $y1['normal_dep'], 0.01);      // 15% × 12 L + 7.5% × 1 L
        $this->assertEqualsWithDelta(50000, $y1['additional_dep'], 0.01);   // 20% × 2 L + 10% × 1 L
        $this->assertEqualsWithDelta(10000, $y1['additional_carried_forward'], 0.01);
        $this->assertEqualsWithDelta(1062500, $y1['closing_wdv'], 0.01);

        $y2 = $calc['years'][$this->fy('FY 2025-26')->id]['blocks'][$block->id];
        $this->assertEqualsWithDelta(1062500, $y2['opening_wdv'], 0.01);
        $this->assertEqualsWithDelta(159375, $y2['normal_dep'], 0.01);      // 15% × 10,62,500
        $this->assertEqualsWithDelta(10000, $y2['additional_dep'], 0.01);   // balance 10% brought forward
        $this->assertEqualsWithDelta(893125, $y2['closing_wdv'], 0.01);

        // Per-asset IT book adds up to the block and keeps the half-rate flag / put-to-use date
        $assets = collect($calc['years'][$this->fy('FY 2024-25')->id]['assets'])->only([$a->id, $b->id, $c->id]);
        $this->assertEqualsWithDelta(237500, $assets->sum(fn ($x) => $x['normal_dep'] + $x['additional_dep']), 0.02);
        $this->assertTrue($assets[$c->id]['half_rate']);
        $this->assertFalse($assets[$b->id]['half_rate']);
        $this->assertEqualsWithDelta(10000, $assets[$c->id]['additional_dep'], 0.01);
    }

    public function test_sale_above_block_wdv_is_short_term_capital_gain_and_ca_book_is_untouched(): void
    {
        [$block, $a, $b] = $this->scenario();
        $caBefore = Asset::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->cid)->orderBy('id')->pluck('accumulated_depreciation', 'id')->all();
        $entriesBefore = DepreciationEntry::withoutGlobalScope(CompanyScope::class)->count();
        Tenant::run($this->cid, function () use ($b) {
            $d = AssetDisposal::orderBy('id')->firstOrFail()->replicate();
            $d->forceFill(['asset_id' => $b->id, 'disposal_number' => 'DSP/TEST/0001', 'disposal_date' => '2025-09-30', 'sale_value' => 1500000, 'disposal_cost' => 0, 'status' => 'completed'])->saveQuietly();
        });
        $this->actingAs($this->admin)->post(route('it-book.compute'), ['fy' => $this->fy('FY 2025-26')->id])->assertRedirect()->assertSessionHasNoErrors();

        $y2 = ItBlockYear::withoutGlobalScope(CompanyScope::class)->where('it_block_id', $block->id)->where('financial_year_id', $this->fy('FY 2025-26')->id)->firstOrFail();
        $this->assertEqualsWithDelta(1500000, (float) $y2->sale_proceeds, 0.01);
        $this->assertEqualsWithDelta(437500, (float) $y2->stcg, 0.01);    // 10,62,500 − 15,00,000
        $this->assertEqualsWithDelta(0, (float) $y2->closing_wdv, 0.01);
        $this->assertEqualsWithDelta(0, (float) $y2->total_dep, 0.01);

        // IT book stored separately on the asset; Companies Act figures and runs unchanged
        $this->assertGreaterThan(0, ItAssetEntry::withoutGlobalScope(CompanyScope::class)->where('asset_id', $a->id)->count());
        $this->assertGreaterThan(0, (float) $a->fresh()->it_accumulated_depreciation);
        $this->assertSame($caBefore, Asset::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->cid)->orderBy('id')->pluck('accumulated_depreciation', 'id')->all());
        $this->assertSame($entriesBefore, DepreciationEntry::withoutGlobalScope(CompanyScope::class)->count());

        $this->get(route('it-book.index', ['fy' => $this->fy('FY 2025-26')->id]))->assertOk()->assertSee('Test P&amp;M', false)->assertSee('STCG u/s 50');
        $this->get(route('assets.show', $a))->assertOk()->assertSee('Income-tax book');
    }

    public function test_reports_3cd_schedule_and_deferred_tax(): void
    {
        $fy = $this->fy('FY 2025-26');
        $this->actingAs($this->admin);
        foreach (['it-depreciation', 'it-additions', 'it-asset-book', 'deferred-tax'] as $rep) {
            $this->get(route('reports.show', [$rep, 'fy' => $fy->id]))->assertOk();
            $x = $this->get(route('reports.show', [$rep, 'fy' => $fy->id, 'export' => 'xlsx']))->assertOk();
            $this->assertStringContainsString('spreadsheetml', $x->headers->get('Content-Type'));
        }
        $this->get(route('reports.show', ['it-depreciation', 'fy' => $fy->id]))->assertSee('clause 32(a)')->assertSee('Plant &amp; machinery (general)', false);
        $pdf = $this->get(route('reports.show', ['it-depreciation', 'fy' => $fy->id, 'export' => 'pdf']))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $d = Tenant::run($this->cid, fn () => app(ItBookService::class)->deferredTax($fy));
        $this->assertNotEmpty($d['rows']);
        foreach ($d['rows'] as $r) {
            $this->assertEqualsWithDelta(round(($r['book_close'] - $r['tax_close']) * $d['rate'] / 100, 2), $r['dt_close'], 0.02);
            $this->assertEqualsWithDelta($r['dt_close'] - $r['dt_open'], $r['movement'], 0.02);
        }
        // Seeded book: saved figures equal a fresh calculation
        $this->get(route('it-book.index', ['fy' => $fy->id]))->assertOk()->assertSee('Deferred tax')->assertDontSee('register changed since');
    }

    public function test_roles_settings_masters_and_isolation(): void
    {
        $fy = $this->fy('FY 2025-26');
        $viewer = User::where('company_id', $this->cid)->where('role', 'viewer')->firstOrFail();
        $this->actingAs($viewer)->get(route('it-book.index'))->assertOk();
        $this->actingAs($viewer)->post(route('it-book.compute'), ['fy' => $fy->id])->assertForbidden();
        $this->actingAs($viewer)->put(route('it-book.settings'), ['it_tax_rate' => 30])->assertForbidden();
        $this->actingAs($this->admin)->put(route('it-book.settings'), ['it_tax_rate' => 34.944])->assertRedirect();
        $this->assertEqualsWithDelta(34.944, (float) \App\Models\Company::find($this->cid)->it_tax_rate, 0.001);

        $this->get(route('admin.it-blocks.index'))->assertOk()->assertSee('PM15');
        $this->post(route('admin.it-blocks.store'), ['code' => 'pm15', 'name' => 'Dup', 'rate' => 15])->assertSessionHasErrors('code');
        $this->post(route('admin.it-blocks.store'), ['code' => 'INT25', 'name' => 'Intangibles', 'rate' => 25])->assertSessionHasNoErrors();

        $acme = User::where('email', 'admin@acme.test')->firstOrFail();
        $this->actingAs($acme)->get(route('it-book.index'))->assertOk()->assertDontSee('PM15')->assertDontSee('Plant &amp; machinery (general)', false);
        $this->actingAs($acme)->get(route('admin.it-blocks.index'))->assertOk()->assertDontSee('INT25');
        $pmId = ItBlock::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->cid)->where('code', 'PM15')->value('id');
        $acmeCat = AssetCategory::withoutGlobalScope(CompanyScope::class)->where('company_id', $acme->company_id)->first();
        if ($acmeCat) {
            $this->actingAs($acme)->put(route('admin.asset-categories.update', $acmeCat->id), ['it_block_id' => $pmId] + $acmeCat->only(['code', 'name', 'asset_code_prefix', 'depreciation_method_id', 'useful_life_years', 'useful_life_months', 'residual_value_percent', 'capitalization_threshold']))
                ->assertSessionHasErrors('it_block_id');
        }
    }
}
