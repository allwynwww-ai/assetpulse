<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auto work orders from PM schedules (feature 3).
 * pm_due_date on work_orders + a unique index makes "one WO per schedule per due date" a database guarantee.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pm_schedules', function (Blueprint $table) {
            $table->boolean('auto_create_wo')->default(true)->after('is_active');
            $table->unsignedSmallInteger('wo_lead_days')->default(3)->after('auto_create_wo')->comment('Raise the WO this many days before the due date');
        });
        Schema::table('work_orders', function (Blueprint $table) {
            $table->date('pm_due_date')->nullable()->after('pm_schedule_id')->comment('Due date of the PM occurrence this WO services (auto WOs)');
            $table->boolean('auto_generated')->default(false)->after('pm_due_date');
            $table->unique(['company_id', 'pm_schedule_id', 'pm_due_date'], 'wo_pm_occurrence_unique');
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropUnique('wo_pm_occurrence_unique');
            $table->dropColumn(['pm_due_date', 'auto_generated']);
        });
        Schema::table('pm_schedules', fn (Blueprint $t) => $t->dropColumn(['auto_create_wo', 'wo_lead_days']));
    }
};
