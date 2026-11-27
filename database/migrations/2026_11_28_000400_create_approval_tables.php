<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Maker-checker approvals (feature 4) for asset additions, transfers and disposals.
 *  - approval_rules: one per company + action; amount threshold, level-1 role, optional level-2 role + threshold.
 *  - approval_requests: the pending action with its validated payload; applied only on final approval.
 *  - approval_steps: each approve / reject decision with the approver's comment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('action', 20)->comment('asset_addition | transfer | disposal');
            $table->boolean('is_active')->default(false);
            $table->decimal('min_amount', 18, 2)->default(0)->comment('Applies when the amount is at least this');
            $table->string('level1_role', 30)->default('company_admin');
            $table->string('level2_role', 30)->nullable();
            $table->decimal('level2_min_amount', 18, 2)->nullable()->comment('Second level only from this amount (null = always when level 2 is set)');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'action']);
        });

        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('request_number', 30);
            $table->string('action', 20);
            $table->string('status', 20)->default('pending')->comment('pending | approved | rejected | cancelled');
            $table->foreignId('asset_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 18, 2)->default(0);
            $table->string('summary', 500);
            $table->json('payload');
            $table->json('rule_snapshot')->nullable();
            $table->unsignedTinyInteger('levels_required')->default(1);
            $table->unsignedTinyInteger('current_level')->default(1);
            $table->foreignId('maker_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('maker_comment')->nullable();
            $table->string('result_type')->nullable();
            $table->unsignedBigInteger('result_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'request_number']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'asset_id', 'status']);
        });

        Schema::create('approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('approval_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('level');
            $table->string('role', 30);
            $table->string('decision', 20)->comment('approved | rejected');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name')->nullable();
            $table->text('comment')->nullable();
            $table->timestamp('decided_at')->useCurrent();
            $table->index(['company_id', 'approval_request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_steps');
        Schema::dropIfExists('approval_requests');
        Schema::dropIfExists('approval_rules');
    }
};
