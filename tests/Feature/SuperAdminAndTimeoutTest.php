<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceSessionTimeout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class SuperAdminAndTimeoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_idle_timeout_is_three_minutes(): void
    {
        $this->assertSame(180, EnforceSessionTimeout::idleTimeoutSeconds());
    }

    public function test_super_admin_logs_in_without_otp_has_no_timeout_and_has_full_access(): void
    {
        $deptId = (string) Str::uuid();
        DB::table('departments')->insert([
            'department_id' => $deptId,
            'name' => 'Executive Office',
            'department_code' => 'EXEC',
            'is_clinical' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $roleId,
            'role_name' => 'Super Administrator',
            'role_slug' => 'super_admin_test',
            'department_id' => $deptId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $empId = (string) Str::uuid();
        DB::table('employees')->insert([
            'employee_id' => $empId,
            'employee_code' => 'EMP-SUPER-TEST',
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'superadmin@hr3.djnrmhs.com',
            'department_id' => $deptId,
            'role_id' => $roleId,
            'position_title' => 'System Super Administrator',
            'employment_status' => 'active',
            'hire_date' => '2024-01-01',
            'is_people_manager' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $superAdmin = User::factory()->create([
            'name' => 'Super Admin',
            'email' => 'superadmin@hr3.djnrmhs.com',
            'password' => Hash::make('SuperAdmin#2026!'),
            'role' => 'admin',
            'is_super_admin' => true,
            'is_active' => true,
            'employee_id' => $empId,
        ]);

        $this->assertTrue($superAdmin->isSuperAdmin());
        $this->assertNotNull($superAdmin->employee_id);

        // Super Admin logs in directly without 2FA/OTP redirect
        $response = $this->post('/login', [
            'email' => 'superadmin@hr3.djnrmhs.com',
            'password' => 'SuperAdmin#2026!',
        ]);
        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($superAdmin);

        // Regular admin still gets 2FA OTP challenge
        $regularAdmin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => false,
            'password' => Hash::make('RegularAdmin#2026!'),
        ]);
        $this->post('/logout');
        $this->post('/login', [
            'email' => $regularAdmin->email,
            'password' => 'RegularAdmin#2026!',
        ])->assertRedirect(route('two-factor.show'));

        // Super Admin has no session idle timeout even after 1 hour idle
        $this->actingAs($superAdmin)
            ->withSession(['hims_last_activity' => time() - 3600])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('idle-logout');

        // Normal user expires after 180+ seconds idle
        $this->actingAs($regularAdmin)
            ->withSession(['hims_last_activity' => time() - 200])
            ->get(route('dashboard'))
            ->assertRedirect(route('landing', ['timeout' => 1]));

        // Super Admin can access both platform admin settings AND HR/workforce modules
        $this->actingAs($superAdmin)->get(route('users.index'))->assertOk();
        $this->actingAs($superAdmin)->get(route('settings.system-administration'))->assertOk();
        $this->actingAs($superAdmin)->get(route('performance.index'))->assertOk();
        $this->actingAs($superAdmin)->get(route('recognition.certificates.index'))->assertOk();
        $this->actingAs($superAdmin)->get(route('succession.index'))->assertOk();
        $this->actingAs($superAdmin)->get(route('reports.index'))->assertOk();
    }

    public function test_ui_fixes_for_progression_back_link_and_training_register_button(): void
    {
        $deptId = (string) Str::uuid();
        DB::table('departments')->insert([
            'department_id' => $deptId,
            'name' => 'Nursing',
            'department_code' => 'NS',
            'is_clinical' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $roleId,
            'role_name' => 'Staff Nurse',
            'role_slug' => 'staff_nurse_'.Str::random(4),
            'department_id' => $deptId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $empId = (string) Str::uuid();
        DB::table('employees')->insert([
            'employee_id' => $empId,
            'employee_code' => 'EMP-UI-01',
            'first_name' => 'Lara',
            'last_name' => 'Gomez',
            'email' => 'lara.gomez@hospital.test',
            'department_id' => $deptId,
            'role_id' => $roleId,
            'position_title' => 'Staff Nurse',
            'employment_status' => 'active',
            'hire_date' => '2024-01-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $staff = User::factory()->create(['role' => 'staff', 'employee_id' => $empId]);

        // Staff progression page links back to Dashboard rather than 403 Employees Directory
        $this->actingAs($staff)
            ->get(route('employees.progression.mine'))
            ->assertOk()
            ->assertSee('Back to Dashboard')
            ->assertDontSee('Back to Directory');

        // Registered user sees Registered badge instead of Register Me on Training Session Detail
        $sessionId = (string) Str::uuid();
        DB::table('training_sessions')->insert([
            'session_id' => $sessionId,
            'session_code' => 'TRN-UI-1',
            'title' => 'UI Session Test',
            'category' => 'clinical',
            'instructor_id' => $empId,
            'session_date' => now()->addDays(5)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'cpd_hours' => 2,
            'capacity' => 30,
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($staff)
            ->post(route('training.register', $sessionId))
            ->assertRedirect();

        $this->actingAs($staff)
            ->get(route('training.sessions.show', $sessionId))
            ->assertOk()
            ->assertSee('Registered')
            ->assertDontSee('Register Me');
    }
}
