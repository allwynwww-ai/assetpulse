<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetDisposal;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\DepreciationEntry;
use App\Models\DepreciationRun;
use App\Models\Scopes\CompanyScope;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Tally XML / CSV journal export: structure, balancing, ledger mapping & fallbacks, roles, tenant isolation, audit. */
class JournalExportTest extends TestCase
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

    private function run_(): DepreciationRun
    {
        return DepreciationRun::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)
            ->where('run_type', 'periodic')->whereIn('status', ['posted', 'finalized'])->orderByDesc('period_end')->firstOrFail();
    }

    private function amounts(\SimpleXMLElement $voucher): array
    {
        $dr = $cr = 0.0;
        foreach ($voucher->{'ALLLEDGERENTRIES.LIST'} as $l) {
            $a = (float) $l->AMOUNT;
            (string) $l->ISDEEMEDPOSITIVE === 'Yes' ? $dr += -$a : $cr += $a;
            $this->assertSame((string) $l->ISDEEMEDPOSITIVE === 'Yes', $a < 0, 'Tally sign convention');
        }

        return [round($dr, 2), round($cr, 2)];
    }

    public function test_depreciation_run_exports_a_balanced_tally_journal(): void
    {
        $run = $this->run_();
        $res = $this->actingAs($this->admin)->get(route('journal.run', [$run, 'xml']))->assertOk();
        $this->assertStringContainsString('attachment;', $res->headers->get('Content-Disposition'));
        $xml = simplexml_load_string($res->getContent());
        $this->assertSame('Import Data', (string) $xml->HEADER->TALLYREQUEST);
        $this->assertSame('Vouchers', (string) $xml->BODY->IMPORTDATA->REQUESTDESC->REPORTNAME);
        $v = $xml->BODY->IMPORTDATA->REQUESTDATA->TALLYMESSAGE->VOUCHER;
        $this->assertSame('Journal', (string) $v['VCHTYPE']);
        $this->assertSame($run->period_end->format('Ymd'), (string) $v->DATE);
        $this->assertSame($run->run_number, (string) $v->VOUCHERNUMBER);
        [$dr, $cr] = $this->amounts($v);
        $this->assertEqualsWithDelta($dr, $cr, 0.01);
        $this->assertEqualsWithDelta((float) DepreciationEntry::withoutGlobalScope(CompanyScope::class)->where('depreciation_run_id', $run->id)->sum('depreciation_amount'), $dr, 0.01);
        $ledgers = collect($v->xpath('ALLLEDGERENTRIES.LIST/LEDGERNAME'))->map(fn ($n) => (string) $n);
        $this->assertContains('Depreciation', $ledgers->all());
        $this->assertTrue($ledgers->contains(fn ($l) => str_starts_with($l, 'Acc Dep - ')), 'seeded mapping used');

        $csv = $this->get(route('journal.run', [$run, 'csv']))->assertOk()->getContent();
        $this->assertStringStartsWith('Date,"Voucher type"', $csv);
        $this->assertTrue(AuditLog::withoutGlobalScope(CompanyScope::class)->where('event', 'exported')->where('user_id', $this->admin->id)->count() >= 2);
    }

    public function test_date_range_covers_disposals_with_profit_or_loss_and_additions(): void
    {
        $this->actingAs($this->admin)->get(route('journal.index', ['from' => '2024-04-01', 'to' => '2026-11-30']))
            ->assertOk()->assertSee('Tally XML')->assertSee('All vouchers balance')->assertSee('Loss on Sale of Fixed Assets');

        $xml = simplexml_load_string($this->get(route('journal.download', ['xml', 'from' => '2024-04-01', 'to' => '2026-11-30', 'sources' => ['disposals']]))->assertOk()->getContent());
        $vouchers = $xml->xpath('//VOUCHER');
        $disposals = AssetDisposal::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)->where('status', 'completed')->orderBy('disposal_date')->get();
        $this->assertCount($disposals->count(), $vouchers);
        foreach ($vouchers as $i => $v) {
            [$dr, $cr] = $this->amounts($v);
            $this->assertEqualsWithDelta($dr, $cr, 0.01);
            $d = $disposals[$i];
            $pl = (float) $d->profit_loss;
            $want = $pl >= 0 ? 'Profit on Sale of Fixed Assets' : 'Loss on Sale of Fixed Assets';
            $line = collect($v->xpath('ALLLEDGERENTRIES.LIST'))->first(fn ($l) => (string) $l->LEDGERNAME === $want);
            $this->assertNotNull($line, $d->disposal_number.' has '.$want);
            $this->assertEqualsWithDelta(abs($pl), abs((float) $line->AMOUNT), 0.01);
        }

        // Additions: new capitalisations only (opening-balance takeovers excluded), credited to the vendor
        $csv = $this->get(route('journal.download', ['csv', 'from' => '2000-01-01', 'to' => '2030-03-31', 'sources' => ['additions']]))->assertOk()->getContent();
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim($csv))));
        array_shift($rows);
        $new = Asset::withoutGlobalScope(CompanyScope::class)->with('vendor')->where('company_id', $this->admin->company_id)->whereNull('opening_balance_date')->where('original_cost', '>', 0)->whereNotNull('capitalization_date')->get();
        $this->assertCount($new->count() * 2, $rows);
        $this->assertEqualsWithDelta((float) $new->sum('original_cost'), array_sum(array_map(fn ($r) => (float) $r[5], $rows)), 0.01);
        $withVendor = $new->first(fn ($a) => $a->vendor_id);
        if ($withVendor) {
            $this->assertTrue(collect($rows)->contains(fn ($r) => $r[2] === $withVendor->asset_code && $r[4] === $withVendor->vendor->name && (float) $r[6] > 0));
        }
        $opening = Asset::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)->whereNotNull('opening_balance_date')->first();
        $this->assertFalse(collect($rows)->contains(fn ($r) => $r[2] === $opening->asset_code));
    }

    public function test_ledger_mapping_save_and_fallback_to_category_gl_code(): void
    {
        $run = $this->run_();
        $this->actingAs($this->admin)->get(route('journal.ledgers'))->assertOk()->assertSee('Acc Dep - Moulds &amp; Dies', false);
        $this->put(route('journal.ledgers.save'), ['voucher_type' => 'Depreciation JV', 'depreciation_expense' => 'Dep A/c', 'use_vendor_ledgers' => '0',
            'categories' => [999999 => ['asset' => 'Hack']]])->assertRedirect(route('journal.ledgers'));
        $s = Company::find($this->admin->company_id)->tally_settings;
        $this->assertSame('Depreciation JV', $s['voucher_type']);
        $this->assertSame([], $s['categories'], 'unknown categories dropped, blank mapping cleared');
        $this->assertSame('Accumulated Depreciation', $s['accumulated_depreciation'], 'blank falls back to default');

        $xml = simplexml_load_string($this->get(route('journal.run', [$run, 'xml']))->assertOk()->getContent());
        $v = $xml->BODY->IMPORTDATA->REQUESTDATA->TALLYMESSAGE->VOUCHER;
        $this->assertSame('Depreciation JV', (string) $v['VCHTYPE']);
        $ledgers = collect($v->xpath('ALLLEDGERENTRIES.LIST/LEDGERNAME'))->map(fn ($n) => (string) $n);
        // Seeded categories carry GL codes (e.g. 6101 expense, 12019 accumulated): those are used when no name is mapped
        $this->assertContains('6101', $ledgers->all());
        $this->assertTrue($ledgers->contains(fn ($l) => preg_match('/^1\d{3}9$/', $l)));
    }

    public function test_roles_and_tenant_isolation(): void
    {
        $run = $this->run_();
        $viewer = User::where('company_id', $this->admin->company_id)->where('role', 'viewer')->firstOrFail();
        $this->actingAs($viewer)->get(route('journal.index'))->assertForbidden();
        $this->actingAs($viewer)->get(route('journal.run', [$run, 'xml']))->assertForbidden();
        $manager = User::where('email', 'assets@precisionpolymers.in')->firstOrFail();
        $this->actingAs($manager)->get(route('journal.index'))->assertOk();
        $this->actingAs($manager)->get(route('journal.ledgers'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('depreciation.show', $run))->assertSee('Tally XML');

        $acme = User::where('email', 'admin@acme.test')->firstOrFail();
        $this->actingAs($acme)->get(route('journal.run', [$run, 'xml']))->assertNotFound();
        $xml = $this->actingAs($acme)->get(route('journal.download', ['xml', 'from' => '2000-01-01', 'to' => '2030-12-31']))->assertOk()->getContent();
        $this->assertStringNotContainsString($run->run_number, $xml);
        $this->assertStringNotContainsString('Precision', $xml);
    }
}
