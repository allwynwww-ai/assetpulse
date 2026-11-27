<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** TEMPORARY endpoint: only the Super Admin can download a full SQL dump. */
class DatabaseBackupTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create([
            'company_id' => null,
            'role' => Role::SuperAdmin,
            'email' => 'superadmin@example.test',
            'name' => 'Platform Super Admin',
        ]);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('superadmin.database-backup'))->assertRedirect(route('login'));
    }

    public function test_company_roles_are_forbidden(): void
    {
        $admin = User::factory()->create(['role' => Role::CompanyAdmin]);
        $this->actingAs($admin)->get(route('superadmin.database-backup'))->assertForbidden();

        $manager = User::factory()->create(['role' => Role::AssetManager, 'email' => 'manager@example.test']);
        $this->actingAs($manager)->get(route('superadmin.database-backup'))->assertForbidden();

        $viewer = User::factory()->create(['role' => Role::Viewer, 'email' => 'viewer@example.test']);
        $this->actingAs($viewer)->get(route('superadmin.database-backup'))->assertForbidden();
    }

    public function test_super_admin_receives_an_sql_attachment(): void
    {
        $super = $this->superAdmin();

        $response = $this->actingAs($super)->get(route('superadmin.database-backup'));
        $response->assertOk();
        $response->assertHeader('content-type', 'application/sql; charset=UTF-8');

        $disposition = $response->headers->get('content-disposition');
        $this->assertNotNull($disposition);
        $this->assertMatchesRegularExpression('/filename=assetpulse-backup-\d{8}-\d{4}\.sql/', $disposition);

        $body = $response->streamedContent();
        $this->assertStringContainsString('AssetPulse database backup', $body);
        $this->assertStringContainsString('Per-table row counts at backup time:', $body);
        $this->assertStringContainsString('companies:', $body);
        $this->assertStringContainsString('users:', $body);
        $this->assertStringContainsString('INSERT INTO', $body);
        $this->assertStringContainsString($super->email, $body);
    }

    public function test_super_admin_sees_the_download_link_and_others_do_not(): void
    {
        $this->withoutVite();
        $super = $this->superAdmin();
        $this->actingAs($super)->get(route('admin.companies.index'))
            ->assertOk()
            ->assertSee(route('superadmin.database-backup', absolute: false), false);

        $admin = User::factory()->create(['role' => Role::CompanyAdmin, 'email' => 'cadm@example.test']);
        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('/superadmin/database-backup');
    }
}
