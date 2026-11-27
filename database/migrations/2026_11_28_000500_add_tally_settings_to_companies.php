<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Journal export (feature 5): per-company Tally ledger mapping. Nullable JSON – existing companies keep working with defaults. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('companies', 'tally_settings')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->json('tally_settings')->nullable()->after('asset_code_padding');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('companies', 'tally_settings')) {
            Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('tally_settings'));
        }
    }
};
