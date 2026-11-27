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
}
