<?php

namespace Tests\Feature;

use App\Mail\AlertMessage;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetDisposal;
use App\Models\AssetStatus;
use App\Models\DepreciationMethod;
use App\Models\Location;
use App\Models\Scopes\CompanyScope;
use App\Models\User;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Maker-checker: thresholds, 1–2 levels, self-approval block, effects only on final approval, rejection, notifications, tenancy. */
class ApprovalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;
    private User $plant;
    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        auth()->logout();
        Mail::fake();
        $this->admin = User::where('email', 'admin@precisionpolymers.in')->firstOrFail();
        $this->manager = User::where('email', 'assets@precisionpolymers.in')->firstOrFail();
        $this->plant = User::where('email', 'plant@precisionpolymers.in')->firstOrFail();
        $this->viewer = User::where('email', 'auditor@precisionpolymers.in')->firstOrFail();
    }

    private function t(callable $fn)
    {
        return Tenant::run($this->admin->company_id, $fn);
    }

    private function latestRequest(): ApprovalRequest
    {
        return ApprovalRequest::withoutGlobalScope(CompanyScope::class)->latest('id')->firstOrFail();
    }

    public function test_seeded_demo_requests_are_in_the_admin_inbox(): void
    {
        $this->actingAs($this->admin)->get(route('approvals.index'))->assertOk()->assertSee('Waiting for me')->assertSee('APR/');
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertSee('waiting for you');
    }

    public function test_transfer_above_threshold_waits_for_approval_and_maker_cannot_self_approve(): void
    {
        [$asset, $to] = $this->t(fn () => [Asset::where('asset_code', 'IMM-0004')->firstOrFail(), null]);
        $to = $this->t(fn () => Location::where('id', '!=', $asset->location_id)->orderBy('code')->firstOrFail());
        $from = $asset->location_id;

        $this->actingAs($this->manager)->post(route('transfers.store'), ['asset_id' => $asset->id, 'transfer_date' => now()->toDateString(), 'to_location_id' => $to->id, 'reason' => 'Move to balance capacity'])
            ->assertRedirect();
        $r = $this->latestRequest();
        $this->assertSame('transfer', $r->action);
        $this->assertSame('pending', $r->status);
        $this->assertSame($from, $asset->fresh()->location_id, 'nothing moves before approval');
        Mail::assertSent(AlertMessage::class, fn ($m) => $m->hasTo($this->admin->email) && str_contains($m->heading, 'Approval needed'));
        Mail::assertNotSent(AlertMessage::class, fn ($m) => $m->hasTo($this->manager->email));

        // Maker cannot approve; viewer cannot either
        $this->actingAs($this->manager)->post(route('approvals.approve', $r))->assertSessionHasErrors('approval');
        $this->actingAs($this->viewer)->post(route('approvals.approve', $r))->assertForbidden();
        // A second transfer of the same asset is blocked while pending
        $this->actingAs($this->admin)->post(route('transfers.store'), ['asset_id' => $asset->id, 'transfer_date' => now()->toDateString(), 'to_location_id' => $to->id, 'reason' => 'Duplicate move'])
            ->assertSessionHasErrors('asset_id');

        $this->actingAs($this->admin)->post(route('approvals.approve', $r), ['comment' => 'OK as discussed'])->assertRedirect(route('approvals.show', $r));
        $r->refresh();
        $this->assertSame('approved', $r->status);
        $this->assertSame($to->id, $asset->fresh()->location_id, 'applied on final approval');
        $this->assertSame($this->manager->id, \App\Models\AssetTransfer::withoutGlobalScope(CompanyScope::class)->find($r->result_id)->requested_by);
        $this->assertSame('OK as discussed', $r->steps()->first()->comment);
        Mail::assertSent(AlertMessage::class, fn ($m) => $m->hasTo($this->manager->email) && str_contains($m->heading, 'Approved'));
    }

    public function test_below_threshold_and_disabled_rules_post_directly(): void
    {
        $asset = $this->t(fn () => Asset::where('asset_code', 'AUX-0006')->firstOrFail()); // NBV ~33 lakh < 50 lakh
        $to = $this->t(fn () => Location::where('id', '!=', $asset->location_id)->orderBy('code')->firstOrFail());
        $this->actingAs($this->admin)->post(route('transfers.store'), ['asset_id' => $asset->id, 'transfer_date' => now()->toDateString(), 'to_location_id' => $to->id, 'reason' => 'Direct move below limit'])
            ->assertRedirect(route('assets.show', $asset));
        $this->assertSame($to->id, $asset->fresh()->location_id);

        $this->t(fn () => ApprovalRule::query()->update(['is_active' => false]));
        $big = $this->t(fn () => Asset::where('asset_code', 'IMM-0005')->firstOrFail());
        $this->actingAs($this->admin)->post(route('transfers.store'), ['asset_id' => $big->id, 'transfer_date' => now()->toDateString(), 'to_location_id' => $to->id, 'reason' => 'Rules switched off'])
            ->assertRedirect(route('assets.show', $big));
        $this->assertSame($to->id, $big->fresh()->location_id);
    }

    public function test_two_level_asset_addition_and_one_person_cannot_approve_both_levels(): void
    {
        [$cat, $slm, $active] = $this->t(fn () => [AssetCategory::where('code', 'IMM')->firstOrFail(), DepreciationMethod::where('code', 'SLM')->value('id'), AssetStatus::idFor(AssetStatus::ACTIVE)]);
        $before = Asset::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)->count();
        $this->actingAs($this->manager)->post(route('assets.store'), ['asset_category_id' => $cat->id, 'name' => 'Approval Test Press', 'asset_status_id' => $active, 'depreciation_method_id' => $slm,
            'useful_life_years' => 15, 'capitalization_date' => now()->toDateString(), 'original_cost' => 7000000, 'residual_value' => 350000, 'quantity' => 1])->assertRedirect();
        $r = $this->latestRequest();
        $this->assertSame('asset_addition', $r->action);
        $this->assertSame(2, $r->levels_required);
        $this->assertSame($before, Asset::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)->count());

        // The admin is the only one who can do level 2, so the admin may not take level 1
        $this->actingAs($this->admin)->post(route('approvals.approve', $r))->assertSessionHasErrors('approval');
        // Plant head approves level 1 …
        $this->actingAs($this->plant)->post(route('approvals.approve', $r), ['comment' => 'Checked PO and GRN'])->assertRedirect();
        $this->assertSame(2, $r->fresh()->current_level);
        $this->assertSame('pending', $r->fresh()->status);
        // … and cannot approve level 2 (role too low)
        $this->actingAs($this->plant)->post(route('approvals.approve', $r))->assertSessionHasErrors('approval');
        $this->actingAs($this->admin)->post(route('approvals.approve', $r))->assertRedirect();
        $r->refresh();
        $this->assertSame('approved', $r->status);
        $asset = Asset::withoutGlobalScope(CompanyScope::class)->where('name', 'Approval Test Press')->firstOrFail();
        $this->assertSame($this->manager->id, $asset->created_by);
        $this->assertStringStartsWith('IMM-', $asset->asset_code);
        $this->actingAs($this->admin)->get(route('approvals.show', $r))->assertOk()->assertSee('Checked PO and GRN')->assertSee('View result');
    }

    public function test_rejection_needs_a_comment_and_changes_nothing(): void
    {
        $r = $this->t(fn () => ApprovalRequest::where('action', 'disposal')->firstOrFail());
        $assetStatus = $r->asset->asset_status_id;
        $this->actingAs($this->admin)->post(route('approvals.reject', $r), ['comment' => ''])->assertSessionHasErrors('comment');
        $this->actingAs($this->admin)->post(route('approvals.reject', $r), ['comment' => 'Get a better quote'])->assertRedirect();
        $this->assertSame('rejected', $r->fresh()->status);
        $this->assertSame($assetStatus, $r->asset->fresh()->asset_status_id);
        $this->assertSame(0, AssetDisposal::withoutGlobalScope(CompanyScope::class)->where('asset_id', $r->asset_id)->count());
        Mail::assertSent(AlertMessage::class, fn ($m) => $m->hasTo($this->manager->email) && str_contains($m->heading, 'Rejected'));
        // Decided requests cannot be approved later
        $this->actingAs($this->plant)->post(route('approvals.approve', $r))->assertSessionHasErrors('approval');
    }

    public function test_disposal_applies_on_approval_with_maker_as_creator(): void
    {
        $r = $this->t(fn () => ApprovalRequest::where('action', 'disposal')->firstOrFail());
        $this->actingAs($this->plant)->post(route('approvals.approve', $r))->assertRedirect();
        $r->refresh();
        $this->assertSame('approved', $r->status);
        $d = AssetDisposal::withoutGlobalScope(CompanyScope::class)->findOrFail($r->result_id);
        $this->assertSame($this->manager->id, $d->created_by);
        $this->assertSame($this->plant->id, $d->approved_by);
        $this->assertTrue($r->asset->fresh()->isDisposed());
    }

    public function test_rules_page_cancel_and_tenant_isolation(): void
    {
        $this->actingAs($this->admin)->get(route('approvals.rules'))->assertOk()->assertSee('Needs approval');
        $this->actingAs($this->admin)->put(route('approvals.rules.save'), ['rules' => [
            'transfer' => ['is_active' => '1', 'min_amount' => '0', 'level1_role' => 'company_admin', 'level2_role' => '', 'level2_min_amount' => ''],
        ]])->assertRedirect(route('approvals.rules'));
        $this->assertEquals(0, (float) $this->t(fn () => ApprovalRule::where('action', 'transfer')->value('min_amount')));
        $this->actingAs($this->manager)->get(route('approvals.rules'))->assertForbidden();

        $r = $this->t(fn () => ApprovalRequest::where('action', 'transfer')->firstOrFail());
        $acme = User::where('email', 'admin@acme.test')->firstOrFail();
        $this->actingAs($acme)->get(route('approvals.show', $r))->assertNotFound();
        $this->actingAs($acme)->post(route('approvals.approve', $r))->assertNotFound();
        $this->actingAs($this->plant)->post(route('approvals.cancel', $r))->assertSessionHasErrors('approval');
        $this->actingAs($this->manager)->post(route('approvals.cancel', $r))->assertRedirect();
        $this->assertSame('cancelled', $r->fresh()->status);
    }

    public function test_request_nobody_can_approve_is_refused(): void
    {
        // Only one company admin exists: an admin-raised request needing a company admin cannot be approved by anyone
        $this->t(fn () => ApprovalRule::where('action', 'transfer')->update(['min_amount' => 0, 'level1_role' => 'company_admin']));
        $asset = $this->t(fn () => Asset::where('asset_code', 'AUX-0006')->firstOrFail());
        $to = $this->t(fn () => Location::where('id', '!=', $asset->location_id)->orderBy('code')->firstOrFail());
        $this->actingAs($this->admin)->post(route('transfers.store'), ['asset_id' => $asset->id, 'transfer_date' => now()->toDateString(), 'to_location_id' => $to->id, 'reason' => 'Nobody can approve'])
            ->assertSessionHasErrors('approval');
    }
}
