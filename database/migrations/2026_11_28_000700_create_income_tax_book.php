<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Income-tax block-of-assets book (feature 7), kept entirely separate from the Companies Act book:
 *  - it_blocks: block of assets with the IT rate (e.g. Plant & machinery 15%) and additional-depreciation eligibility
 *  - asset_categories.it_block_id; assets.it_block_id / it_additional_eligible / it_opening_wdv overrides
 *  - it_block_years: statutory block-wise WDV computation per financial year (s.32 / s.43(6) / s.50)
 *  - it_asset_entries: per-asset IT book (allocation of block depreciation) with IT accumulated depreciation
 *  - assets.it_accumulated_depreciation / it_wdv: running IT book on the asset (never touches the CA columns)
 *  - companies.it_tax_rate: rate for the deferred tax summary
 * All additive and nullable / defaulted – existing data and Companies Act runs are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('it_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name');
            $table->decimal('rate', 5, 2)->comment('IT depreciation rate % (WDV)');
            $table->boolean('additional_eligible')->default(false)->comment('s.32(1)(iia) additional depreciation on new plant & machinery');
            $table->string('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'code']);
        });

        Schema::table('asset_categories', function (Blueprint $table) {
            $table->foreignId('it_block_id')->nullable()->after('gl_depreciation_expense_account')->constrained('it_blocks')->nullOnDelete();
        });
        Schema::table('assets', function (Blueprint $table) {
            $table->foreignId('it_block_id')->nullable()->after('amc_expiry_date')->constrained('it_blocks')->nullOnDelete()->comment('Overrides the category block');
            $table->boolean('it_additional_eligible')->nullable()->after('it_block_id')->comment('null = per block; false for second-hand / office / vehicles');
            $table->decimal('it_opening_wdv', 18, 2)->nullable()->after('it_additional_eligible')->comment('Tax WDV at go-live for taken-over assets');
            $table->decimal('it_accumulated_depreciation', 18, 2)->default(0)->after('it_opening_wdv');
            $table->decimal('it_wdv', 18, 2)->nullable()->after('it_accumulated_depreciation');
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->decimal('it_tax_rate', 6, 3)->default(25.168)->after('depreciation_basis')->comment('Effective tax rate for deferred tax');
        });

        Schema::create('it_block_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('it_block_id')->constrained('it_blocks')->restrictOnDelete();
            $table->foreignId('financial_year_id')->constrained()->restrictOnDelete();
            $table->decimal('rate', 5, 2);
            $table->decimal('opening_wdv', 18, 2)->default(0);
            $table->decimal('additions_full', 18, 2)->default(0)->comment('Put to use >= 180 days');
            $table->decimal('additions_half', 18, 2)->default(0)->comment('Put to use < 180 days');
            $table->decimal('sale_proceeds', 18, 2)->default(0);
            $table->decimal('wdv_before_dep', 18, 2)->default(0);
            $table->decimal('normal_dep', 18, 2)->default(0);
            $table->decimal('additional_dep', 18, 2)->default(0);
            $table->decimal('additional_brought_forward', 18, 2)->default(0);
            $table->decimal('additional_carried_forward', 18, 2)->default(0);
            $table->decimal('total_dep', 18, 2)->default(0);
            $table->decimal('closing_wdv', 18, 2)->default(0);
            $table->decimal('stcg', 18, 2)->default(0)->comment('+ short-term capital gain (s.50(1)), - loss when the block ceases (s.50(2))');
            $table->json('details')->nullable();
            $table->foreignId('computed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('computed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'it_block_id', 'financial_year_id'], 'it_block_year_unique');
        });

        Schema::create('it_asset_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained()->restrictOnDelete();
            $table->foreignId('financial_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('it_block_id')->constrained('it_blocks')->restrictOnDelete();
            $table->decimal('opening_wdv', 18, 2)->default(0);
            $table->decimal('addition', 18, 2)->default(0);
            $table->date('put_to_use_date')->nullable();
            $table->boolean('half_rate')->default(false);
            $table->decimal('sale_proceeds', 18, 2)->default(0);
            $table->decimal('normal_dep', 18, 2)->default(0);
            $table->decimal('additional_dep', 18, 2)->default(0);
            $table->decimal('additional_carried_forward', 18, 2)->default(0);
            $table->decimal('closing_wdv', 18, 2)->default(0);
            $table->decimal('accumulated_dep', 18, 2)->default(0)->comment('IT accumulated depreciation to the year end');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['asset_id', 'financial_year_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('it_asset_entries');
        Schema::dropIfExists('it_block_years');
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('it_tax_rate'));
        Schema::table('assets', function (Blueprint $t) {
            $t->dropConstrainedForeignId('it_block_id');
            $t->dropColumn(['it_additional_eligible', 'it_opening_wdv', 'it_accumulated_depreciation', 'it_wdv']);
        });
        Schema::table('asset_categories', fn (Blueprint $t) => $t->dropConstrainedForeignId('it_block_id'));
        Schema::dropIfExists('it_blocks');
    }
};
