<?php

namespace Tests\Feature;

use App\Mail\AlertDigest;
use App\Models\AlertLog;
use App\Models\Asset;
use App\Models\JobRun;
use App\Models\PmSchedule;
use App\Models\Scopes\CompanyScope;
use App\Models\User;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Daily email alerts: milestones, de-duplication, preferences, idempotent daily run, cron endpoint, pages. */
class EmailAlertsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        auth()->logout();
        $this->admin = User::where('email', 'admin@precisionpolymers.in')->firstOrFail();
        // Start from a clean slate: no expiries anywhere in the demo data, no PMs due
        Asset::withoutGlobalScope(CompanyScope::class)->update(['warranty_expiry_date' => null, 'insurance_expiry_date' => null, 'amc_expiry_date' => null]);
        PmSchedule::withoutGlobalScope(CompanyScope::class)->update(['next_due_date' => now()->addYear()->toDateString(), 'auto_create_wo' => false]);
        AlertLog::withoutGlobalScope(CompanyScope::class)->delete();
        JobRun::query()->delete();
        \App\Models\SparePart::withoutGlobalScope(CompanyScope::class)->update(['min_level' => 0, 'reorder_level' => 0]); // stock alerts: SparePartsTest
        // Seeded maker-checker demo requests/rules are covered by ApprovalWorkflowTest
        \App\Models\ApprovalRequest::withoutGlobalScope(CompanyScope::class)->delete();
        \App\Models\ApprovalRule::withoutGlobalScope(CompanyScope::class)->update(['is_active' => false]);
    }

    private function asset(): Asset
    {
        return Asset::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)->orderBy('id')->firstOrFail();
    }

    public function test_digest_sends_each_milestone_once_and_respects_preferences(): void
    {
        Mail::fake();
        $a = $this->asset();
        $a->forceFill(['insurance_expiry_date' => now()->addDays(25)->toDateString(), 'amc_expiry_date' => now()->addDays(90)->toDateString()])->saveQuietly();

        $this->artisan('app:daily', ['--company' => $this->admin->company_id])->assertSuccessful();

        // Admin + asset manager get it (defaults on); the viewer (auditor) does not
        Mail::assertSent(AlertDigest::class, fn ($m) => $m->hasTo('admin@precisionpolymers.in') && $m->items->count() === 1
            && str_contains($m->items->first()['title'], 'Insurance expires in 25 days'));
        Mail::assertSent(AlertDigest::class, fn ($m) => $m->hasTo('assets@precisionpolymers.in'));
        Mail::assertNotSent(AlertDigest::class, fn ($m) => $m->hasTo('auditor@precisionpolymers.in'));
        Mail::assertNotSent(AlertDigest::class, fn ($m) => $m->hasTo('admin@acme.test'));
        $this->assertTrue(AlertLog::withoutGlobalScope(CompanyScope::class)->where('alert_key', "insurance:{$a->id}:".now()->addDays(25)->toDateString().':30')->exists());

        // Same day again: skipped (idempotent); forced: nothing new to send
        Mail::fake();
        $this->artisan('app:daily', ['--company' => $this->admin->company_id])->assertSuccessful();
        $this->artisan('app:daily', ['--company' => $this->admin->company_id, '--force' => true])->assertSuccessful();
        Mail::assertNothingSent();

        // Next milestone (7 days) is a new alert
        $a->forceFill(['insurance_expiry_date' => now()->addDays(6)->toDateString()])->saveQuietly();
        $this->admin->forceFill(['notification_preferences' => ['email' => true, 'expiry' => false, 'pm' => true, 'approvals' => true, 'stock' => true]])->save();
        $this->artisan('app:daily', ['--company' => $this->admin->company_id, '--force' => true])->assertSuccessful();
        Mail::assertSent(AlertDigest::class, fn ($m) => $m->hasTo('assets@precisionpolymers.in') && str_contains($m->items->first()['title'], 'expires in 6 days'));
        Mail::assertNotSent(AlertDigest::class, fn ($m) => $m->hasTo('admin@precisionpolymers.in'));
    }

    public function test_pm_due_and_overdue_alerts(): void
    {
        Mail::fake();
        $pm = PmSchedule::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)->where('is_active', true)->firstOrFail();
        $pm->forceFill(['next_due_date' => now()->subDays(3)->toDateString()])->saveQuietly();
        $this->artisan('app:daily', ['--company' => $this->admin->company_id, '--force' => true])->assertSuccessful();
        Mail::assertSent(AlertDigest::class, fn ($m) => $m->hasTo('admin@precisionpolymers.in') && $m->items->contains(fn ($i) => $i['category'] === 'pm' && str_contains($i['title'], 'PM overdue by 3 days')));
    }

    public function test_alerts_page_profile_preferences_and_roles(): void
    {
        $this->asset()->forceFill(['warranty_expiry_date' => now()->addDays(10)->toDateString()])->saveQuietly();
        $this->actingAs($this->admin)->get(route('alerts.index'))->assertOk()->assertSee('Warranty expires in 10 days')->assertSee('Run daily jobs now');
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertSee('warranty, insurance or AMC expiring');

        $this->actingAs($this->admin)->patch(route('profile.alerts'), ['email' => '1', 'pm' => '1'])->assertRedirect();
        $p = $this->admin->fresh()->alertPreferences();
        $this->assertTrue($p['email'] && $p['pm']);
        $this->assertFalse($p['expiry'] || $p['approvals'] || $p['stock']);
        $this->actingAs($this->admin)->get(route('profile.edit'))->assertOk()->assertSee('Email alerts');

        $viewer = User::where('email', 'auditor@precisionpolymers.in')->firstOrFail();
        $this->actingAs($viewer)->get(route('alerts.index'))->assertOk()->assertDontSee('Run daily jobs now');
        $this->actingAs($viewer)->post(route('alerts.run'))->assertForbidden();

        Mail::fake();
        $this->actingAs($this->admin)->post(route('alerts.run'))->assertRedirect()->assertSessionHas('success');
        $this->assertTrue(JobRun::where('trigger', 'manual')->where('company_id', $this->admin->company_id)->exists());
    }

    public function test_cron_endpoint_requires_token(): void
    {
        config(['assetpulse.cron_token' => null]);
        $this->get('/cron/daily')->assertNotFound();
        config(['assetpulse.cron_token' => 'secret-token-123']);
        $this->get('/cron/daily?token=wrong')->assertForbidden();
        Mail::fake();
        $this->postJson('/cron/daily', [], ['X-Cron-Token' => 'secret-token-123'])->assertOk()->assertJsonPath('ok', true);
        $this->assertTrue(JobRun::where('trigger', 'endpoint')->where('status', 'done')->exists());
        // Second call the same day is skipped
        $this->get('/cron/daily?token=secret-token-123')->assertOk()->assertJsonPath('skipped', true);
    }
}
