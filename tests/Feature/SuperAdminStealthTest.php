<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SuperAdminStealthTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $regularAdmin;

    private User $hrManager;

    private string $superEmpId;

    protected function setUp(): void
    {
        parent::setUp();

        $deptId = (string) Str::uuid();
        DB::table('departments')->insert([
            'department_id' => $deptId,
            'name' => 'Administration',
            'department_code' => 'ADM',
            'is_clinical' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $roleId,
            'role_name' => 'System Administrator',
            'role_slug' => 'admin',
            'department_id' => $deptId,
            'is_clinical' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->superEmpId = (string) Str::uuid();
        DB::table('employees')->insert([
            'employee_id' => $this->superEmpId,
            'employee_code' => 'EMP-SUPER-001',
            'first_name' => 'Secret',
            'last_name' => 'Overlord',
            'email' => 'secret.overlord@hospital.test',
            'department_id' => $deptId,
            'role_id' => $roleId,
            'hire_date' => '2024-01-01',
            'employment_status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->superAdmin = User::factory()->create([
            'name' => 'Secret Overlord',
            'email' => 'secret.overlord@hospital.test',
            'role' => 'admin',
            'is_super_admin' => true,
            'is_active' => true,
            'employee_id' => $this->superEmpId,
        ]);

        $this->regularAdmin = User::factory()->create([
            'name' => 'Regular Admin',
            'email' => 'regular.admin@hospital.test',
            'role' => 'admin',
            'is_super_admin' => false,
            'is_active' => true,
        ]);

        $this->hrManager = User::factory()->create([
            'name' => 'HR Manager',
            'email' => 'hr.manager@hospital.test',
            'role' => 'hr_manager',
            'is_super_admin' => false,
            'is_active' => true,
        ]);

        $this->actingAs($this->superAdmin);
        AuditTrail::record('super_secret_action', 'users', (string) $this->superAdmin->id);
    }

    public function test_non_superadmin_cannot_see_or_access_superadmin_in_users(): void
    {
        $list = $this->actingAs($this->regularAdmin)->get(route('users.index'));
        $list->assertOk();
        $list->assertSee('Regular Admin');
        $list->assertDontSee('Secret Overlord');
        $list->assertDontSee('secret.overlord@hospital.test');

        $jsonList = $this->actingAs($this->regularAdmin)->getJson(route('users.index'));
        $jsonList->assertOk();
        $jsonList->assertJsonMissing(['email' => 'secret.overlord@hospital.test']);

        $this->actingAs($this->regularAdmin)->get(route('users.edit', $this->superAdmin))->assertNotFound();
        $this->actingAs($this->regularAdmin)->delete(route('users.destroy', $this->superAdmin))->assertNotFound();
        $this->actingAs($this->regularAdmin)->post(route('users.toggle-active', $this->superAdmin->id))->assertNotFound();
        $this->actingAs($this->regularAdmin)->post(route('users.unlock', $this->superAdmin->id))->assertNotFound();
    }

    public function test_non_superadmin_cannot_see_or_access_superadmin_employee(): void
    {
        $dir = $this->actingAs($this->hrManager)->get(route('employees.index'));
        $dir->assertOk();
        $dir->assertDontSee('Secret Overlord');
        $dir->assertDontSee('EMP-SUPER-001');

        $this->actingAs($this->hrManager)->get(route('employees.show', $this->superEmpId))->assertNotFound();
        $this->actingAs($this->hrManager)->get(route('employees.edit', $this->superEmpId))->assertNotFound();
    }

    public function test_non_superadmin_cannot_see_superadmin_in_audit_logs_or_global_search(): void
    {
        $audit = $this->actingAs($this->regularAdmin)->get(route('audit-logs.index'));
        $audit->assertOk();
        $audit->assertDontSee('Secret Overlord');
        $audit->assertDontSee('super_secret_action');

        $search = $this->actingAs($this->regularAdmin)->getJson(route('search', ['q' => 'Secret Overlord']));
        $search->assertOk();
        $search->assertJson(['total' => 0, 'results' => []]);
        $search->assertDontSee('secret.overlord@hospital.test');
    }

    public function test_superadmin_retains_full_visibility(): void
    {
        $list = $this->actingAs($this->superAdmin)->get(route('users.index'));
        $list->assertOk();
        $list->assertSee('Secret Overlord');

        $dir = $this->actingAs($this->superAdmin)->get(route('employees.index'));
        $dir->assertOk();
        $dir->assertSee('Secret Overlord');
    }
}
