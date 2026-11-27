<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email alerts (feature 2): per-user preferences, a de-duplication log of alerts already sent,
 * and a log of daily job runs (scheduler / cron endpoint). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('notification_preferences')->nullable()->after('phone');
        });

        Schema::create('alert_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('alert_key', 191)->comment('e.g. warranty:12:2026-12-31:30');
            $table->string('category', 20);
            $table->unsignedInteger('recipients')->default(0);
            $table->timestamp('sent_at')->useCurrent();
            $table->unique(['company_id', 'alert_key']);
        });

        Schema::create('job_runs', function (Blueprint $table) {
            $table->id();
            $table->string('job', 40);
            $table->date('run_date');
            $table->unsignedBigInteger('company_id')->default(0)->comment('0 = all companies');
            $table->string('trigger', 20)->default('scheduler')->comment('scheduler | endpoint | manual | console');
            $table->string('status', 20)->default('running');
            $table->json('summary')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->index(['job', 'run_date']);
            $table->index(['company_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_runs');
        Schema::dropIfExists('alert_logs');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('notification_preferences'));
    }
};
