<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opening-register import (feature 1).
 *  - assets: per-asset shift basis override (Schedule II extra shift) and AMC contract fields.
 *  - asset_imports: one row per uploaded file; holds the parsed rows between preview and commit.
 * Additive only – safe on existing data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->string('shift_basis', 10)->nullable()->after('wdv_rate')->comment('single|double|triple; null = run parameter');
            $table->string('amc_vendor')->nullable()->after('insurance_expiry_date');
            $table->date('amc_expiry_date')->nullable()->after('amc_vendor');
        });

        Schema::create('asset_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('filename');
            $table->string('status', 20)->default('previewed')->comment('previewed | committed | discarded');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('error_rows')->default(0);
            $table->decimal('total_cost', 18, 2)->default(0);
            $table->decimal('total_opening_acc', 18, 2)->default(0);
            $table->longText('rows')->nullable()->comment('JSON: parsed + validated rows');
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_imports');
        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn(['shift_basis', 'amc_vendor', 'amc_expiry_date']);
        });
    }
};
