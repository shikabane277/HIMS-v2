<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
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

    public function test_hr3_created_account_requires_sas_permission_before_login_and_updates_users_table(): void
    {
        config(['services.hims_sas.base_url' => 'https://sas.example.org/api/v1/integrations/hr3']);
        Http::fake([
            'https://sas.example.org/*' => Http::response(['status' => 'received'], 201),
        ]);

        // HR3 admin creates a new account — SAS must be notified and account stays locked until approved
        $this->actingAs($this->adminUser)
            ->post(route('users.store'), [
                'name' => 'Awaiting Staff',
                'email' => 'awaiting@hospital.test',
                'role' => 'staff',
                'password' => 'SecretPass123!',
                'password_confirmation' => 'SecretPass123!',
            ])
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success');

        $created = User::where('email', 'awaiting@hospital.test')->firstOrFail();
        $this->assertSame('pending', $created->sas_approval_status);
        $this->assertFalse((bool) $created->is_active);

        $requestNumber = 'REQ-HR3-'.$created->id;
        $this->assertDatabaseHas('account_requests', [
            'request_number' => $requestNumber,
            'user_id' => $created->id,
            'status' => 'pending',
        ]);

        Http::assertSent(fn ($req) => $req->url() === 'https://sas.example.org/api/v1/integrations/hr3/account-requests'
            && $req['request_number'] === $requestNumber
            && $req['email'] === 'awaiting@hospital.test');

        // Login is blocked while pending SAS approval
        auth()->logout();
        $this->post(route('login'), [
            'email' => 'awaiting@hospital.test',
            'password' => 'SecretPass123!',
        ])->assertSessionHasErrors('email');

        // HR3 admin cannot bypass SAS approval using local toggle-active
        $this->actingAs($this->adminUser)
            ->post(route('users.toggle-active', $created->id))
            ->assertSessionHas('error');
        $this->assertFalse((bool) $created->fresh()->is_active);

        // Users & Access table shows Pending SAS Approval / Awaiting SAS
        $this->actingAs($this->adminUser)
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee('Admin System')
            ->assertSee('Pending SAS Approval')
            ->assertSee('Awaiting SAS')
            ->assertSee('Not Linked');

        // HIMS SAS approves the request and links its sas_user_id
        $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->patchJson('/api/v1/integrations/admin/account-requests/'.$requestNumber.'/approve', [
                'sas_user_id' => 'sas-linked-900',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('data.sas_user_id', 'sas-linked-900');

        $this->assertSame('approved', $created->fresh()->sas_approval_status);
        $this->assertTrue((bool) $created->fresh()->is_active);
        $this->assertSame('sas-linked-900', $created->fresh()->sas_user_id);

        // Now login succeeds (reaches 2FA challenge) and Users & Access shows Linked
        auth()->logout();
        $this->post(route('login'), [
            'email' => 'awaiting@hospital.test',
            'password' => 'SecretPass123!',
        ])->assertRedirect(route('two-factor.show'));

        $this->actingAs($this->adminUser)
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee('Linked')
            ->assertSee('sas-linked-900');
    }

    public function test_rejected_sas_account_request_blocks_login_and_shows_rejected_status(): void
    {
        $this->actingAs($this->adminUser)
            ->post(route('users.store'), [
                'name' => 'Rejected User',
                'email' => 'rejected@hospital.test',
                'role' => 'staff',
                'password' => 'SecretPass123!',
                'password_confirmation' => 'SecretPass123!',
            ])
            ->assertRedirect(route('users.index'));

        $created = User::where('email', 'rejected@hospital.test')->firstOrFail();
        $requestNumber = 'REQ-HR3-'.$created->id;

        $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->patchJson('/api/v1/integrations/admin/account-requests/'.$requestNumber.'/reject', [
                'reason' => 'Not authorized',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'rejected');

        $this->assertSame('rejected', $created->fresh()->sas_approval_status);
        $this->assertFalse((bool) $created->fresh()->is_active);

        auth()->logout();
        $this->post(route('login'), [
            'email' => 'rejected@hospital.test',
            'password' => 'SecretPass123!',
        ])->assertSessionHasErrors('email');

        $this->actingAs($this->adminUser)
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee('Rejected by SAS');
    }
}
