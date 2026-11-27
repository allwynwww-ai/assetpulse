<?php

namespace Tests\Feature;

use App\Mail\AlertDigest;
use App\Models\Location;
use App\Models\Scopes\CompanyScope;
use App\Models\SparePart;
use App\Models\SparePartStock;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Spare parts: moving-average receipts, issues to WOs (parts cost), returns, counts, transfers, low-stock alerts, roles, isolation. */
class SparePartsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $l1;
    private int $l2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        auth()->logout();
        $this->admin = User::where('email', 'admin@precisionpolymers.in')->firstOrFail();
        [$this->l1, $this->l2] = Location::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)->orderBy('id')->limit(2)->pluck('id')->all();
    }

    private function newPart(array $over = []): SparePart
    {
        $this->actingAs($this->admin)->post(route('spare-parts.store'), $over + ['part_code' => 'T-001', 'name' => 'Test seal', 'uom' => 'Nos',
            'min_level' => 2, 'reorder_level' => 5, 'is_active' => 1, 'opening_qty' => 10, 'opening_location_id' => $this->l1, 'opening_cost' => 100])
            ->assertSessionHasNoErrors()->assertRedirect();

        return SparePart::withoutGlobalScope(CompanyScope::class)->where('part_code', $over['part_code'] ?? 'T-001')->firstOrFail();
    }

    private function wo(): WorkOrder
    {
        return WorkOrder::withoutGlobalScope(CompanyScope::class)->where('company_id', $this->admin->company_id)->whereIn('status', ['open', 'in_progress'])->orderByDesc('id')->firstOrFail();
    }

    private function stock(SparePart $p, int $loc): float
    {
        return (float) SparePartStock::withoutGlobalScope(CompanyScope::class)->where('spare_part_id', $p->id)->where('location_id', $loc)->value('quantity');
    }

    public function test_receipts_use_moving_average_and_ledger_balances(): void
    {
        $p = $this->newPart();
        $this->post(route('spare-parts.receive', $p), ['location_id' => $this->l2, 'quantity' => 30, 'unit_cost' => 140, 'movement_date' => now()->toDateString(), 'reference' => 'INV-9'])
            ->assertSessionHasNoErrors();
        $p->refresh();
        $this->assertEqualsWithDelta((10 * 100 + 30 * 140) / 40, (float) $p->unit_cost, 0.0001); // 130
        $this->assertSame(10.0, $this->stock($p, $this->l1));
        $this->assertSame(30.0, $this->stock($p, $this->l2));
        $mv = StockMovement::withoutGlobalScope(CompanyScope::class)->where('spare_part_id', $p->id)->orderBy('id')->get();
        $this->assertSame(['receipt', 'receipt'], $mv->pluck('type')->all());
        $this->assertEqualsWithDelta(5200, (float) $mv->sum('value'), 0.01);
        $this->assertMatchesRegularExpression('#^STK/\d{4}/\d{4}$#', $mv->first()->movement_number);
        $this->get(route('spare-parts.show', $p))->assertOk()->assertSee('T-001')->assertSee('INV-9');
        $this->get(route('spare-parts.ledger', ['part' => $p->id]))->assertOk()->assertSee('Receipt');
        $this->get(route('spare-parts.index'))->assertOk()->assertSee('Test seal');
    }

    public function test_issue_to_work_order_feeds_parts_cost_and_return_reverses_it(): void
    {
        $p = $this->newPart();
        $wo = $this->wo();
        $before = (float) $wo->parts_cost;
        $this->post(route('spare-parts.issue', $p), ['location_id' => $this->l1, 'quantity' => 4, 'movement_date' => now()->toDateString(), 'work_order_id' => $wo->id])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta($before + 400, (float) $wo->fresh()->parts_cost, 0.01);
        $this->assertSame(6.0, $this->stock($p, $this->l1));

        // Not enough stock at that location → refused, nothing posted
        $this->post(route('spare-parts.issue', $p), ['location_id' => $this->l1, 'quantity' => 7, 'movement_date' => now()->toDateString(), 'work_order_id' => $wo->id])->assertSessionHasErrors('quantity');
        $this->post(route('spare-parts.issue', $p), ['location_id' => $this->l2, 'quantity' => 1, 'movement_date' => now()->toDateString(), 'work_order_id' => $wo->id])->assertSessionHasErrors('quantity');
        $this->assertSame(6.0, $this->stock($p, $this->l1));

        // Return: at most what was issued
        $this->post(route('spare-parts.return', $p), ['location_id' => $this->l1, 'quantity' => 5, 'movement_date' => now()->toDateString(), 'work_order_id' => $wo->id])->assertSessionHasErrors('quantity');
        $this->post(route('spare-parts.return', $p), ['location_id' => $this->l1, 'quantity' => 1, 'movement_date' => now()->toDateString(), 'work_order_id' => $wo->id])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta($before + 300, (float) $wo->fresh()->parts_cost, 0.01);
        $this->assertSame(7.0, $this->stock($p, $this->l1));
        $this->get(route('work-orders.show', $wo))->assertOk()->assertSee('Parts from stores')->assertSee('T-001');

        // Completing with a parts cost below what stores issued is refused
        $this->post(route('work-orders.complete', $wo), ['completed_at' => now()->subMinute()->format('Y-m-d H:i'), 'parts_cost' => 10, 'action_taken' => 'Done', 'root_cause' => 'Wear'])->assertSessionHasErrors('parts_cost');
        $this->post(route('work-orders.complete', $wo), ['completed_at' => now()->subMinute()->format('Y-m-d H:i'), 'parts_cost' => $wo->fresh()->parts_cost, 'action_taken' => 'Done', 'root_cause' => 'Wear'])->assertSessionHasNoErrors();
        // Closed WO: no more issues
        $this->post(route('spare-parts.issue', $p), ['location_id' => $this->l1, 'quantity' => 1, 'movement_date' => now()->toDateString(), 'work_order_id' => $wo->id])->assertSessionHasErrors('work_order_id');
    }

    public function test_count_adjustment_and_transfer_between_locations(): void
    {
        $p = $this->newPart();
        $this->post(route('spare-parts.adjust', $p), ['location_id' => $this->l1, 'counted_qty' => 8, 'movement_date' => now()->toDateString(), 'remarks' => 'Physical count'])->assertSessionHasNoErrors();
        $this->assertSame(8.0, $this->stock($p, $this->l1));
        $adj = StockMovement::withoutGlobalScope(CompanyScope::class)->where('spare_part_id', $p->id)->where('type', 'adjustment')->firstOrFail();
        $this->assertEqualsWithDelta(-2, (float) $adj->quantity, 0.001);
        $this->assertEqualsWithDelta(-200, (float) $adj->value, 0.01);

        $this->post(route('spare-parts.transfer', $p), ['location_id' => $this->l1, 'to_location_id' => $this->l1, 'quantity' => 1, 'movement_date' => now()->toDateString()])->assertSessionHasErrors('to_location_id');
        $this->post(route('spare-parts.transfer', $p), ['location_id' => $this->l1, 'to_location_id' => $this->l2, 'quantity' => 3, 'movement_date' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(5.0, $this->stock($p, $this->l1));
        $this->assertSame(3.0, $this->stock($p, $this->l2));
        $this->assertEqualsWithDelta(800, (float) StockMovement::withoutGlobalScope(CompanyScope::class)->where('spare_part_id', $p->id)->sum('value'), 0.01, 'transfers are value-neutral');
    }

    public function test_low_stock_alerts_in_digest_bell_and_list(): void
    {
        Mail::fake();
        $p = $this->newPart();
        $this->post(route('spare-parts.issue', $p), ['location_id' => $this->l1, 'quantity' => 6, 'movement_date' => now()->toDateString(), 'work_order_id' => $this->wo()->id])->assertSessionHasNoErrors();
        $this->assertSame('reorder', $p->fresh()->stockStatus());
        $this->get(route('spare-parts.index', ['stock' => 'low']))->assertOk()->assertSee('T-001')->assertSee('Reorder');
        $this->get(route('dashboard'))->assertOk()->assertSee('at or below reorder level');

        $items = Tenant::run($this->admin->company_id, fn () => app(\App\Services\Alerts\AlertCollector::class)->all()->where('category', 'stock'));
        $this->assertTrue($items->contains(fn ($i) => str_contains($i['title'], 'T-001')));
        $summary = Tenant::run($this->admin->company_id, fn () => app(\App\Services\Alerts\Notifier::class)->digest());
        Mail::assertSent(AlertDigest::class, fn ($m) => $m->hasTo('admin@precisionpolymers.in'));
        $this->assertGreaterThan(0, $summary['by_category']['stock'] ?? 0);
        // Same low-stock episode is not emailed twice
        $again = Tenant::run($this->admin->company_id, fn () => app(\App\Services\Alerts\Notifier::class)->digest());
        $this->assertSame(0, $again['by_category']['stock'] ?? 0);
    }

    public function test_roles_and_tenant_isolation(): void
    {
        $p = $this->newPart();
        $viewer = User::where('company_id', $this->admin->company_id)->where('role', 'viewer')->firstOrFail();
        $this->actingAs($viewer)->get(route('spare-parts.index'))->assertOk();
        $this->actingAs($viewer)->get(route('spare-parts.show', $p))->assertOk()->assertDontSee('Post receipt');
        $this->actingAs($viewer)->post(route('spare-parts.receive', $p), ['location_id' => $this->l1, 'quantity' => 1, 'unit_cost' => 1, 'movement_date' => now()->toDateString()])->assertForbidden();
        $this->actingAs($viewer)->get(route('spare-parts.create'))->assertForbidden();
        $manager = User::where('email', 'assets@precisionpolymers.in')->firstOrFail();
        $this->actingAs($manager)->post(route('spare-parts.receive', $p), ['location_id' => $this->l1, 'quantity' => 1, 'unit_cost' => 100, 'movement_date' => now()->toDateString()])->assertSessionHasNoErrors();

        $acme = User::where('email', 'admin@acme.test')->firstOrFail();
        $this->actingAs($acme)->get(route('spare-parts.show', $p))->assertNotFound();
        $this->actingAs($acme)->get(route('spare-parts.index'))->assertOk()->assertDontSee('T-001')->assertDontSee('HYD-SEAL-80');
        $acmeLoc = Location::withoutGlobalScope(CompanyScope::class)->where('company_id', $acme->company_id)->value('id');
        // PPPL user cannot post into another company's location
        $this->actingAs($this->admin)->post(route('spare-parts.receive', $p), ['location_id' => $acmeLoc, 'quantity' => 1, 'unit_cost' => 1, 'movement_date' => now()->toDateString()])->assertSessionHasErrors('location_id');
        // Duplicate part code refused within the company
        $this->post(route('spare-parts.store'), ['part_code' => 'T-001', 'name' => 'Dup', 'uom' => 'Nos'])->assertSessionHasErrors('part_code');
    }
}
