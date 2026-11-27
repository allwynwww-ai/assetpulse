<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\Company;
use App\Support\Tenant;
use Illuminate\Database\Seeder;

/**
 * Demo data for the newer modules, for Precision Polymers (PPPL) only.
 * Idempotent: every section checks whether its data already exists, so it is safe
 * to run on every container start (app:demo-extras) and on an existing live database.
 * Other companies (e.g. the blank TESTCO) are never touched.
 */
class FeatureDemoSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::where('code', 'PPPL')->first();
        if (! $company) {
            return;
        }
        Tenant::run($company->id, function () use ($company) {
            foreach (get_class_methods($this) as $m) {
                if (str_starts_with($m, 'seed') && $m !== 'seed') {
                    $this->{$m}($company);
                }
            }
        });
    }

    /** Feature 2: AMC contracts on the moulding machines so expiry alerts have something to show. */
    protected function seedAmc(Company $company): void
    {
        if (Asset::whereNotNull('amc_vendor')->exists()) {
            return;
        }
        $imm = Asset::whereHas('category', fn ($q) => $q->where('code', 'IMM'))->orderBy('asset_code')->take(3)->get();
        foreach ($imm as $i => $a) {
            $a->forceFill(['amc_vendor' => ['Milacron Service India', 'Engel Machinery India', 'Ferromatik Service'][$i] ?? 'OEM service',
                'amc_expiry_date' => now()->addDays([45, 6, 200][$i] ?? 120)->toDateString()])->saveQuietly();
        }
    }

    /** Feature 4: approval rules, a plant head (second approver) and three pending requests raised by the asset manager. */
    protected function seedApprovals(Company $company): void
    {
        $plantHead = \App\Models\User::withTrashed()->where('email', 'plant@precisionpolymers.in')->first();
        if (! $plantHead) {
            $plantHead = \App\Models\User::create(['company_id' => $company->id, 'role' => \App\Enums\Role::AssetManager->value, 'name' => 'Vikram Jadhav',
                'email' => 'plant@precisionpolymers.in', 'password' => \Illuminate\Support\Facades\Hash::make('password'), 'designation' => 'Plant Head – Chakan']);
            $plantHead->forceFill(['email_verified_at' => now()])->save();
        }
        if (! \App\Models\ApprovalRule::exists()) {
            \App\Models\ApprovalRule::create(['action' => 'asset_addition', 'is_active' => true, 'min_amount' => 1000000, 'level1_role' => 'asset_manager', 'level2_role' => 'company_admin', 'level2_min_amount' => 5000000]);
            \App\Models\ApprovalRule::create(['action' => 'transfer', 'is_active' => true, 'min_amount' => 5000000, 'level1_role' => 'asset_manager']);
            \App\Models\ApprovalRule::create(['action' => 'disposal', 'is_active' => true, 'min_amount' => 100000, 'level1_role' => 'asset_manager', 'level2_role' => 'company_admin', 'level2_min_amount' => 1000000]);
        }
        if (\App\Models\ApprovalRequest::withTrashed()->exists()) {
            return;
        }
        $maker = \App\Models\User::where('email', 'assets@precisionpolymers.in')->first();
        if (! $maker) {
            return;
        }
        $svc = app(\App\Services\ApprovalService::class);
        $today = now()->toDateString();
        try {
            if ($imm = Asset::where('asset_code', 'IMM-0010')->first()) {
                $to = \App\Models\Location::where('id', '!=', $imm->location_id)->where('type', 'plant')->orderBy('code')->first();
                if ($to && ! $imm->isDisposed()) {
                    $svc->submit('transfer', (float) $imm->current_book_value, ['asset_id' => $imm->id, 'transfer_date' => $today, 'to_location_id' => $to->id, 'reason' => 'Capacity balancing – 220T press needed for the new EV connector programme', 'affects_depreciation' => false],
                        "Transfer {$imm->asset_code} – {$imm->name}: ".($imm->location?->name ?? '—')." → {$to->name}. Reason: capacity balancing for the EV connector programme", $imm, $maker, 'Tooling trials start next week.');
                }
            }
            if ($dry = Asset::where('asset_code', 'AUX-0002')->first()) {
                if (! $dry->isDisposed() && ($dry->last_depreciation_date === null || $dry->last_depreciation_date->lte(now()))) {
                    $nbv = (float) app(\App\Services\DisposalService::class)->preview($dry, $today)['nbv'];
                    $svc->submit('disposal', $nbv, ['asset_id' => $dry->id, 'disposal_date' => $today, 'disposal_type' => 'sale', 'buyer_name' => 'Shree Ganesh Plastics Machinery', 'sale_value' => 350000, 'disposal_cost' => 5000, 'reason' => 'Replaced by central drying system; units idle since Aug'],
                        "Sale of {$dry->asset_code} – {$dry->name} · NBV ".inr($nbv).' · sale value '.inr(350000).' to Shree Ganesh Plastics Machinery', $dry, $maker);
                }
            }
            $cat = \App\Models\AssetCategory::where('code', 'IMM')->first();
            if ($cat) {
                $data = ['name' => 'Injection Moulding Machine 300T – Engel victory', 'asset_category_id' => $cat->id, 'location_id' => \App\Models\Location::where('type', 'plant')->orderBy('code')->value('id'),
                    'depreciation_method_id' => $cat->depreciation_method_id, 'asset_status_id' => \App\Models\AssetStatus::idFor(\App\Models\AssetStatus::ACTIVE),
                    'capitalization_date' => $today, 'purchase_date' => $today, 'original_cost' => 8500000, 'residual_value' => 425000, 'useful_life_years' => $cat->useful_life_years ?: 15,
                    'useful_life_months' => 0, 'quantity' => 1, 'unit_of_measure' => 'Nos', 'invoice_number' => 'ENG/26-27/0412'];
                $svc->submit('asset_addition', 8500000, $data, 'Add asset “Injection Moulding Machine 300T – Engel victory” (Injection Moulding Machines) – cost '.inr(8500000), null, $maker, 'PO 4500012876 – machine installed and trial-run done.');
            }
        } catch (\Throwable $e) {
            $this->command?->warn('Demo approval requests skipped: '.$e->getMessage());
        }
    }
    /** Feature 5: Tally ledger names for the demo company (category GL codes stay as the fallback). */
    protected function seedTallyLedgers(Company $company): void
    {
        if (! empty($company->fresh()->tally_settings)) {
            return;
        }
        $names = [
            'IMM' => 'Plant & Machinery - Moulding Machines', 'MLD' => 'Moulds & Dies', 'AUX' => 'Plant & Machinery - Auxiliaries',
            'COMP' => 'Computers', 'SRV' => 'Servers & Networks', 'VEH' => 'Vehicles', 'FUR' => 'Furniture & Fixtures',
            'ELE' => 'Electrical Installations', 'BLD' => 'Factory Building', 'INS' => 'Tools, Gauges & Instruments',
        ];
        $cats = [];
        foreach (\App\Models\AssetCategory::whereIn('code', array_keys($names))->get() as $c) {
            $cats[$c->id] = ['asset' => $names[$c->code], 'accumulated' => 'Acc Dep - '.$names[$c->code], 'expense' => 'Depreciation'];
        }
        $company->forceFill(['tally_settings' => [
            'voucher_type' => 'Journal', 'depreciation_expense' => 'Depreciation', 'accumulated_depreciation' => 'Accumulated Depreciation',
            'fixed_assets' => 'Fixed Assets', 'capital_creditors' => 'Capital Creditors', 'use_vendor_ledgers' => true,
            'sale_proceeds' => 'Fixed Asset Sale Receivable', 'disposal_expenses' => 'Disposal Expenses Payable',
            'profit_on_sale' => 'Profit on Sale of Fixed Assets', 'loss_on_sale' => 'Loss on Sale of Fixed Assets',
            'categories' => $cats,
        ]])->saveQuietly();
    }
    /** Feature 6: a small maintenance stores – receipts, one issue to an open WO, two parts below reorder level. */
    protected function seedSpareParts(Company $company): void
    {
        if (\App\Models\SparePart::withTrashed()->exists()) {
            return;
        }
        $loc = fn (string $like) => \App\Models\Location::where('name', 'like', "%{$like}%")->value('id') ?? \App\Models\Location::value('id');
        $vendor = fn (string $like) => \App\Models\Vendor::where('name', 'like', "%{$like}%")->value('id');
        $svc = app(\App\Services\SparePartService::class);
        $date = now()->subDays(20)->toDateString();
        $parts = [
            // code, name, category, uom, min, reorder, reorder qty, vendor, location, qty, rate
            ['HYD-SEAL-80', 'Hydraulic cylinder seal kit 80 mm', 'Hydraulics', 'Set', 2, 4, 6, 'Milacron', 'Chakan', 7, 4850],
            ['HTR-BND-60', 'Barrel heater band 60 x 50 mm, 450 W', 'Heaters', 'Nos', 6, 10, 20, 'Engel', 'Chakan', 24, 1350],
            ['TC-J-150', 'Thermocouple J-type 150 mm', 'Electrical', 'Nos', 5, 8, 20, 'Schneider', 'Chakan', 6, 620],
            ['NZL-TIP-12', 'Nozzle tip 12 mm (hardened)', 'Screw & barrel', 'Nos', 2, 3, 4, 'Ferromatik', 'Tool Room', 5, 3900],
            ['CHK-RNG-45', 'Non-return check ring assembly 45 mm', 'Screw & barrel', 'Nos', 1, 2, 2, 'Milacron', 'Chakan', 1, 18500],
            ['FLT-HYD-10', 'Hydraulic return filter element 10 micron', 'Hydraulics', 'Nos', 4, 6, 12, 'Atlas', 'Ranjangaon', 14, 2150],
            ['CTR-25A', 'Contactor 25 A, 415 V coil', 'Electrical', 'Nos', 2, 3, 5, 'Schneider', 'Ranjangaon', 8, 2680],
            ['EJP-6X200', 'Ejector pin 6 x 200 mm (nitrided)', 'Mould spares', 'Nos', 20, 40, 100, 'Sai Mould', 'Tool Room', 120, 145],
        ];
        $wo = \App\Models\WorkOrder::whereIn('status', ['open', 'in_progress'])->orderBy('id')->first();
        foreach ($parts as [$code, $name, $cat, $uom, $min, $re, $rq, $v, $l, $qty, $rate]) {
            $p = \App\Models\SparePart::create(['part_code' => $code, 'name' => $name, 'category' => $cat, 'uom' => $uom,
                'min_level' => $min, 'reorder_level' => $re, 'reorder_qty' => $rq, 'vendor_id' => $vendor($v), 'is_active' => true]);
            $svc->receive($p, $loc($l), $qty, $rate, $date, ['vendor_id' => $p->vendor_id, 'reference' => 'Opening stock']);
        }
        if ($wo) {
            $svc->issue(\App\Models\SparePart::where('part_code', 'HTR-BND-60')->first(), $loc('Chakan'), 4, now()->subDays(2)->toDateString(), $wo, 'Replaced zone 2 & 3 heaters');
            $svc->issue(\App\Models\SparePart::where('part_code', 'HYD-SEAL-80')->first(), $loc('Chakan'), 4, now()->subDays(2)->toDateString(), $wo, 'Clamp cylinder reseal');
        }
    }
    /** Feature 7: IT blocks (Appendix I rates), category mapping, tax WDV for taken-over assets, computed IT book. */
    protected function seedItBook(Company $company): void
    {
        if (\App\Models\ItBlock::withTrashed()->exists()) {
            return;
        }
        $blocks = [];
        foreach ([
            ['PM15', 'Plant & machinery (general)', 15, true, 'Appendix I, Part A, III(1)'],
            ['CMP40', 'Computers including software', 40, false, 'Appendix I, Part A, III(5)'],
            ['MV15', 'Motor cars & vehicles (not on hire)', 15, false, 'Appendix I, Part A, III(1)'],
            ['FF10', 'Furniture & fittings incl. electrical fittings', 10, false, 'Appendix I, Part A, II'],
            ['BLD10', 'Buildings (factory / non-residential)', 10, false, 'Appendix I, Part A, I(1)'],
        ] as [$code, $name, $rate, $addl, $notes]) {
            $blocks[$code] = \App\Models\ItBlock::create(['code' => $code, 'name' => $name, 'rate' => $rate, 'additional_eligible' => $addl, 'notes' => $notes]);
        }
        $map = ['IMM' => 'PM15', 'MLD' => 'PM15', 'AUX' => 'PM15', 'INS' => 'PM15', 'COMP' => 'CMP40', 'SRV' => 'CMP40', 'VEH' => 'MV15', 'FUR' => 'FF10', 'ELE' => 'FF10', 'BLD' => 'BLD10'];
        foreach (\App\Models\AssetCategory::whereIn('code', array_keys($map))->get() as $c) {
            $c->forceFill(['it_block_id' => $blocks[$map[$c->code]]->id])->saveQuietly();
        }
        // Taken-over assets: tax WDV at go-live ≈ cost × (1 − rate)^completed years (first year at half rate if put to use < 180 days)
        $catBlock = \App\Models\AssetCategory::pluck('it_block_id', 'id');
        $rates = \App\Models\ItBlock::pluck('rate', 'id');
        foreach (\App\Models\Asset::whereNotNull('opening_balance_date')->where('original_cost', '>', 0)->get() as $a) {
            $r = (float) ($rates[$catBlock[$a->asset_category_id] ?? 0] ?? 0) / 100;
            if (! $r || ! $a->capitalization_date) {
                continue;
            }
            $wdv = (float) $a->original_cost;
            $fyStart = $a->capitalization_date->month >= 4 ? $a->capitalization_date->year : $a->capitalization_date->year - 1;
            for ($y = $fyStart; $y < $a->opening_balance_date->copy()->addDay()->year - ($a->opening_balance_date->copy()->addDay()->month >= 4 ? 0 : 1); $y++) {
                $half = $y === $fyStart && $a->capitalization_date->diffInDays(\Illuminate\Support\Carbon::create($y + 1, 3, 31)) + 1 < 180;
                $wdv -= $wdv * ($half ? $r / 2 : $r);
            }
            $a->forceFill(['it_opening_wdv' => round($wdv, 2)])->saveQuietly();
        }
        // Second-hand moulding machine bought from another moulder: no additional depreciation
        \App\Models\Asset::where('name', 'like', '%Two-shot%')->first()?->forceFill(['it_additional_eligible' => false])->saveQuietly();

        $last = \App\Models\FinancialYear::where('end_date', '<', now()->toDateString())->orderByDesc('end_date')->first();
        if ($last) {
            app(\App\Services\IncomeTax\ItBookService::class)->compute($last);
        }
    }
}
