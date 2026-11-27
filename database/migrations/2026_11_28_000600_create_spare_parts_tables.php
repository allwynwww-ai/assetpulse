<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spare-parts inventory (feature 6): parts master, stock per location, and a stock ledger of every
 * receipt / issue (to a work order) / return / adjustment / transfer, valued at moving average cost.
 * New tables only – nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spare_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('part_code', 40);
            $table->string('name');
            $table->string('category', 60)->nullable()->comment('Free text, e.g. Hydraulics, Heaters, Electrical');
            $table->string('make_model')->nullable();
            $table->string('uom', 20)->default('Nos');
            $table->decimal('unit_cost', 18, 4)->default(0)->comment('Moving average cost');
            $table->decimal('min_level', 14, 3)->default(0)->comment('Safety stock');
            $table->decimal('reorder_level', 14, 3)->default(0);
            $table->decimal('reorder_qty', 14, 3)->nullable();
            $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete()->comment('Preferred supplier');
            $table->string('bin_location', 60)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'part_code']);
        });

        Schema::create('spare_part_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('spare_part_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 14, 3)->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['spare_part_id', 'location_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('movement_number', 30);
            $table->foreignId('spare_part_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('type', 20)->comment('receipt | issue | return | adjustment | transfer_out | transfer_in');
            $table->date('movement_date');
            $table->decimal('quantity', 14, 3)->comment('Signed: + in, - out');
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->decimal('value', 18, 2)->default(0)->comment('Signed');
            $table->decimal('balance_after', 14, 3)->default(0)->comment('Stock at this location after the movement');
            $table->foreignId('work_order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference', 60)->nullable()->comment('Invoice / GRN / challan number');
            $table->string('remarks', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['company_id', 'movement_date']);
            $table->index(['spare_part_id', 'movement_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('spare_part_stocks');
        Schema::dropIfExists('spare_parts');
    }
};
