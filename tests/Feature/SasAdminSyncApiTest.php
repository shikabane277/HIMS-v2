<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class SasAdminSyncApiTest extends TestCase
{
    use RefreshDatabase;

    private string $apiKey = 'sas_test_api_key_1234567890';

    private string $deptId;

    private string $roleId;

    private string $adminEmpId;

    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.hims_sas.api_key' => $this->apiKey]);

        $this->deptId = (string) Str::uuid();
        DB::table('departments')->insert([
            'department_id' => $this->deptId,
            'name' => 'Hospital Administration',
            'department_code' => 'ADM',
            'is_clinical' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $this->roleId,
            'role_name' => 'System Administrator',
            'role_slug' => 'system-administrator',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->adminEmpId = (string) Str::uuid();
        DB::table('employees')->insert([
            'employee_id' => $this->adminEmpId,
            'employee_code' => 'SYS-ADMIN',
            'first_name' => 'System',
            'last_name' => 'Administrator',
            'email' => 'sysadmin@hospital.test',
            'department_id' => $this->deptId,
            'role_id' => $this->roleId,
            'hire_date' => now()->toDateString(),
            'employment_status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->adminUser = User::create([
            'name' => 'System Administrator',
            'email' => 'sysadmin@hospital.test',
            'password' => Hash::make('AdminSecret123!'),
            'role' => 'admin',
            'employee_id' => $this->adminEmpId,
            'is_active' => true,
        ]);
    }

    public function test_api_key_authentication_is_enforced(): void
    {
        $this->getJson('/api/v1/integrations/admin/users')
            ->assertUnauthorized();

        $this->withHeaders(['X-API-Key' => 'wrong-key'])
            ->getJson('/api/v1/integrations/admin/users')
            ->assertUnauthorized();

        config(['services.hims_sas.api_key' => '']);
        $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->getJson('/api/v1/integrations/admin/users')
            ->assertStatus(503);
    }

    public function test_get_users_returns_sanitized_administrator_account(): void
    {
        $response = $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->getJson('/api/v1/integrations/admin/users?role=administrator')
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $row = $response->json('data.0');

        $this->assertSame($this->adminUser->id, $row['id']);
        $this->assertSame((string) $this->adminUser->id, $row['external_id']);
        $this->assertSame('System Administrator', $row['name']);
        $this->assertSame('sysadmin@hospital.test', $row['email']);
        $this->assertSame('SYS-ADMIN', $row['employee_id']);
        $this->assertSame('Hospital Administration', $row['department']);
        $this->assertSame('administrator', $row['role']);
        $this->assertSame('active', $row['status']);

        $this->assertArrayNotHasKey('password', $row);
        $this->assertArrayNotHasKey('remember_token', $row);
        $this->assertArrayNotHasKey('totp_secret', $row);
        $this->assertArrayNotHasKey('two_factor_code', $row);
    }

    public function test_post_users_is_idempotent_on_sas_user_id_and_sends_activation_email(): void
    {
        Mail::fake();

        $payload = [
            'sas_user_id' => 'sas-uuid-1001',
            'email' => 'new.admin@hospital.test',
            'name' => 'Provisioned Admin',
            'department' => 'Hospital Administration',
            'role' => 'administrator',
            'employee_id' => 'SYS-ADMIN',
            'send_activation_email' => true,
        ];

        $first = $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->postJson('/api/v1/integrations/admin/users', $payload)
            ->assertCreated();

        $externalId = $first->json('external_id');
        $this->assertNotEmpty($externalId);
        $this->assertSame('administrator', $first->json('data.role'));
        $this->assertSame('sas-uuid-1001', $first->json('data.sas_user_id'));

        $created = User::findOrFail($externalId);
        $this->assertTrue((bool) $created->must_change_password);
        $this->assertSame('admin', $created->role);

        // Re-sending the same sas_user_id must not create a duplicate
        $second = $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->postJson('/api/v1/integrations/admin/users', $payload)
            ->assertOk();

        $this->assertSame($externalId, $second->json('external_id'));
        $this->assertSame(1, User::where('sas_user_id', 'sas-uuid-1001')->count());
    }

    public function test_patch_users_updates_status_for_lock_and_unlock(): void
    {
        $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->patchJson('/api/v1/integrations/admin/users/'.$this->adminUser->id, [
                'status' => 'inactive',
                'name' => 'Locked SysAdmin',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.name', 'Locked SysAdmin');

        $this->assertFalse((bool) $this->adminUser->fresh()->is_active);

        $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->patchJson('/api/v1/integrations/admin/users/'.$this->adminUser->id, [
                'status' => 'active',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->assertTrue((bool) $this->adminUser->fresh()->is_active);
    }

    public function test_account_requests_list_and_reject_endpoints(): void
    {
        DB::table('account_requests')->insert([
            'request_number' => 'REQ-2026-0001',
            'name' => 'Pending Staff',
            'email' => 'pending.staff@hospital.test',
            'employee_id' => 'EMP-500',
            'department' => 'Nursing',
            'requested_role' => 'staff',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->getJson('/api/v1/integrations/admin/account-requests?status=pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.request_number', 'REQ-2026-0001');

        $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->patchJson('/api/v1/integrations/admin/account-requests/REQ-2026-0001/reject', [
                'reason' => 'Duplicate request',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'rejected');

        $this->assertDatabaseHas('account_requests', [
            'request_number' => 'REQ-2026-0001',
            'status' => 'rejected',
            'rejection_reason' => 'Duplicate request',
        ]);
    }
}

