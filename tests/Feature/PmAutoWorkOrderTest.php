<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\PmSchedule;
use App\Models\Scopes\CompanyScope;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\MaintenanceService;
use App\Services\PmWorkOrderGenerator;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Auto work orders from time- and meter-based PM schedules: due detection, no duplicates, lifecycle, tenant scope. */
class PmAutoWorkOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        auth()->logout();
        Mail::fake();
        $this->admin = User::where('email', 'admin@precisionpolymers.in')->firstOrFail();
    }

    private function inTenant(callable $fn)
    {
        return Tenant::run($this->admin->company_id, $fn);
    }

    private function freshPm(array $attrs): PmSchedule
    {
        return $this->inTenant(function () use ($attrs) {
            $asset = Asset::whereHas('status', fn ($q) => $q->where('code', 'ACTIVE'))->orderBy('id')->firstOrFail();
            // Only our schedule may be due
            PmSchedule::query()->update(['is_active' => false]);

            return PmSchedule::create($attrs + ['asset_id' => $asset->id, 'title' => 'Test PM', 'frequency_unit' => 'months', 'frequency_interval' => 1,
                'start_date' => now()->subMonths(2)->toDateString(), 'alert_days_before' => 7, 'is_active' => true, 'auto_create_wo' => true, 'wo_lead_days' => 3]);
        });
    }

    public function test_time_based_pm_raises_one_work_order_per_due_date(): void
    {
        $pm = $this->freshPm(['next_due_date' => now()->addDays(2)->toDateString(), 'checklist' => "Check oil\nClean filter"]);
        $gen = app(PmWorkOrderGenerator::class);

        $res = $this->inTenant(fn () => $gen->run());
        $this->assertSame(1, $res['created']);
        $wo = $this->inTenant(fn () => WorkOrder::where('pm_schedule_id', $pm->id)->firstOrFail());
        $this->assertTrue($wo->auto_generated);
        $this->assertSame('preventive', $wo->type);
        $this->assertSame(now()->addDays(2)->toDateString(), $wo->pm_due_date->toDateString());
        $this->assertStringContainsString('Check oil', $wo->description);

        // Running again (or the daily job) does not duplicate
        $this->assertSame(0, $this->inTenant(fn () => $gen->run())['created']);
        $this->artisan('app:daily', ['--company' => $this->admin->company_id, '--force' => true])->assertSuccessful();
        $this->assertSame(1, $this->inTenant(fn () => WorkOrder::where('pm_schedule_id', $pm->id)->count()));

        // Completing the WO rolls the schedule forward; the next occurrence is not due yet
        $this->actingAs($this->admin);
        $this->inTenant(fn () => app(MaintenanceService::class)->complete($wo->fresh(), ['completed_at' => now()->toDateTimeString()]));
        $this->assertSame(0, $this->inTenant(fn () => $gen->run())['created']);
        // …but once the new due date arrives, a new WO is raised
        $this->inTenant(fn () => $pm->fresh()->forceFill(['next_due_date' => now()->toDateString()])->save());
        $this->assertSame(1, $this->inTenant(fn () => $gen->run())['created']);
        $this->assertSame(2, $this->inTenant(fn () => WorkOrder::where('pm_schedule_id', $pm->id)->count()));
    }

    public function test_not_due_inactive_and_opted_out_schedules_are_ignored(): void
    {
        $pm = $this->freshPm(['next_due_date' => now()->addDays(10)->toDateString()]);
        $gen = app(PmWorkOrderGenerator::class);
        $this->assertSame(0, $this->inTenant(fn () => $gen->run())['created']);
        $this->inTenant(fn () => $pm->forceFill(['next_due_date' => now()->subDay()->toDateString(), 'auto_create_wo' => false])->save());
        $this->assertSame(0, $this->inTenant(fn () => $gen->run())['created']);
        $this->inTenant(fn () => $pm->forceFill(['auto_create_wo' => true, 'is_active' => false])->save());
        $this->assertSame(0, $this->inTenant(fn () => $gen->run())['created']);
    }

    public function test_meter_based_pm_raises_work_order_when_units_reached(): void
    {
        $pm = $this->freshPm(['frequency_unit' => 'running_hours', 'frequency_interval' => 2000, 'meter_last_service_reading' => 10000,
            'meter_current_reading' => 11500, 'meter_daily_average' => 20, 'next_due_date' => now()->addDays(25)->toDateString()]);
        $gen = app(PmWorkOrderGenerator::class);
        $this->assertSame(0, $this->inTenant(fn () => $gen->run())['created']);
        $this->inTenant(fn () => $pm->forceFill(['meter_current_reading' => 12050])->save());
        $res = $this->inTenant(fn () => $gen->run());
        $this->assertSame(1, $res['created']);
        $this->assertSame(now()->toDateString(), $res['work_orders'][0]['due']);
    }

    public function test_button_and_tenant_isolation(): void
    {
        $pm = $this->freshPm(['next_due_date' => now()->toDateString()]);
        $this->actingAs($this->admin)->post(route('pm-schedules.generate'))->assertRedirect(route('work-orders.index', ['auto' => 1]));
        $this->actingAs($this->admin)->get(route('work-orders.index', ['auto' => 1]))->assertOk()->assertSee('AUTO · PM')->assertSee('PM: Test PM');
        $acme = User::where('email', 'admin@acme.test')->firstOrFail();
        $this->actingAs($acme)->get(route('work-orders.index', ['auto' => 1]))->assertOk()->assertDontSee('PM: Test PM');
        $this->assertSame(0, WorkOrder::withoutGlobalScope(CompanyScope::class)->where('company_id', $acme->company_id)->where('auto_generated', true)->count());
        $viewer = User::where('email', 'auditor@precisionpolymers.in')->firstOrFail();
        $this->actingAs($viewer)->post(route('pm-schedules.generate'))->assertForbidden();
    }
}
