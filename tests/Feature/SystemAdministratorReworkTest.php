<?php

namespace Tests\Feature;

use App\Contracts\AiProvider;
use App\Mail\SupervisorDigestMail;
use App\Models\User;
use App\Services\Ai\AiManager;
use App\Support\AuditTrail;
use App\Support\Roles;
use App\Support\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class SystemAdministratorReworkTest extends TestCase
{
    use RefreshDatabase;

    private string $deptId;

    private string $roleId;

    private string $adminEmpId;

    private User $adminUser;

    private string $hrEmpId;

    private User $hrUser;

    private string $staffEmpId;

    private User $staffUser;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction(
                'concat',
                fn (...$parts) => implode('', array_map(fn ($part) => $part ?? '', $parts))
            );
        }

        $this->deptId = (string) Str::uuid();
        DB::table('departments')->insert([
            'department_id' => $this->deptId,
            'name' => 'Platform Operations',
            'department_code' => 'OPS',
            'is_clinical' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $this->roleId,
            'role_name' => 'Staff Nurse',
            'role_slug' => 'staff',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->adminEmpId = $this->createEmployee('System', 'Administrator', 'sysadmin@hospital.test');
        $this->adminUser = $this->createUser('admin', $this->adminEmpId, 'AdminSecret123!');

        $this->hrEmpId = $this->createEmployee('HR', 'Director', 'hr@hospital.test');
        $this->hrUser = $this->createUser('hr_manager', $this->hrEmpId);

        $this->staffEmpId = $this->createEmployee('Clinical', 'Staff', 'staff@hospital.test');
        $this->staffUser = $this->createUser('staff', $this->staffEmpId);
    }

    public function test_role_alias_and_system_manage_gate_parity(): void
    {
        $aliasedAdmin = $this->createUser('system-administrator', null);

        $this->assertTrue($this->adminUser->isAdmin());
        $this->assertTrue($this->adminUser->hasRole('system-administrator'));
        $this->assertTrue($aliasedAdmin->isAdmin());
        $this->assertTrue($aliasedAdmin->hasRole(Roles::ADMIN));
        $this->assertSame(Roles::ADMIN, Roles::normalize('system-administrator'));
        $this->assertFalse($this->adminUser->canCompleteReviews());

        $this->assertTrue(Gate::forUser($this->adminUser)->allows('system.manage'));
        $this->assertTrue(Gate::forUser($aliasedAdmin)->allows('system.manage'));
        $this->assertFalse(Gate::forUser($this->hrUser)->allows('system.manage'));
        $this->assertFalse(Gate::forUser($this->staffUser)->allows('system.manage'));

        $this->assertTrue(Gate::forUser($this->adminUser)->allows('view-departments'));
        $this->assertFalse(Gate::forUser($this->adminUser)->allows('manage-departments'));
        $this->assertFalse(Gate::forUser($this->adminUser)->allows('manage-performance'));
        $this->assertFalse(Gate::forUser($this->adminUser)->allows('manage-competency'));
        $this->assertFalse(Gate::forUser($this->adminUser)->allows('manage-learning'));
        $this->assertFalse(Gate::forUser($this->adminUser)->allows('manage-training'));
        $this->assertFalse(Gate::forUser($this->adminUser)->allows('manage-succession'));
        $this->assertFalse(Gate::forUser($this->adminUser)->allows('manage-recognition'));
    }

    public function test_admin_has_org_wide_read_access_but_is_blocked_from_hr_workforce_writes(): void
    {
        $this->actingAs($this->adminUser);

        // Org-wide read visibility remains 200 OK
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('employees.index'))->assertOk();
        $this->get(route('employees.show', $this->staffEmpId))->assertOk();
        $this->get(route('departments.index'))->assertOk();
        $this->get(route('performance.index'))->assertOk();
        $this->get(route('performance.reviews.index'))->assertOk();
        $this->get(route('competency.index'))->assertOk();
        $this->get(route('competency.credentials.index'))->assertOk();
        $this->get(route('competency.role-requirements.index'))->assertOk();
        $this->get(route('learning.index'))->assertOk();
        $this->get(route('training.index'))->assertOk();
        $this->get(route('training.venues.index'))->assertOk();
        $this->get(route('succession.index'))->assertOk();
        $this->get(route('recognition.index'))->assertOk();
        $this->get(route('reports.index'))->assertOk();

        // HR / clinical workforce mutations are forbidden (403); manual employee add is removed (405)
        $fakeId = (string) Str::uuid();
        $this->post('/employees', [])->assertStatus(405);
        $this->put(route('employees.update', $this->staffEmpId), [])->assertForbidden();
        $this->delete(route('departments.destroy', $this->deptId))->assertForbidden();
        $this->post(route('performance.cycles.store'), [])->assertForbidden();
        $this->post(route('performance.reviews.store'), [])->assertForbidden();
        $this->post(route('performance.reviews.goals.store', $fakeId), [])->assertForbidden();
        $this->post(route('performance.kpis.store'), [])->assertForbidden();
        $this->post(route('performance.reviews.pip.store', $fakeId), [])->assertForbidden();
        $this->post(route('competency.domains.store'), [])->assertForbidden();
        $this->post(route('competency.role-requirements.store'), [])->assertForbidden();
        $this->post(route('learning.courses.store'), [])->assertForbidden();
        $this->post(route('learning.pathways.store'), [])->assertForbidden();
        $this->post(route('learning.assignments.store'), [])->assertForbidden();
        $this->post(route('training.sessions.store'), [])->assertForbidden();
        $this->post(route('training.venues.store'), [])->assertForbidden();
        $this->post(route('succession.positions.store'), [])->assertForbidden();
        $this->post(route('succession.candidates.store'), [])->assertForbidden();
        $this->post(route('recognition.badges.store'), [])->assertForbidden();
        $this->post(route('recognition.posts.store'), [])->assertForbidden();
        $this->post(route('recognition.react', $fakeId), ['reaction_type' => 'clap'])->assertForbidden();
        $this->post(route('recognition.comments.store', $fakeId), ['comment_text' => 'Nice'])->assertForbidden();
    }

    public function test_system_administration_panel_and_two_factor_enforcement_policy(): void
    {
        // Non-admins are blocked
        $this->actingAs($this->hrUser)
            ->get(route('settings.system-administration'))
            ->assertForbidden();

        // System Admin can open settings panel
        $this->actingAs($this->adminUser)
            ->get(route('settings.system-administration'))
            ->assertOk()
            ->assertSee('System Administration')
            ->assertSee('2FA Enforcement Policy')
            ->assertSee('Notification Emails');

        // Configure 2FA enforcement for hr_manager + require authenticator app
        $this->actingAs($this->adminUser)
            ->patch(route('settings.two-factor-enforcement.update'), [
                'two_factor_enforced_roles' => ['admin', 'hr_manager'],
                'two_factor_require_authenticator' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertContains('hr_manager', SystemSettings::twoFactorEnforcedRoles());
        $this->assertNotContains('supervisor', SystemSettings::twoFactorEnforcedRoles());
        $this->assertTrue(SystemSettings::roleRequiresAuthenticator('hr_manager'));

        // Enforced role cannot disable their authenticator app
        $this->hrUser->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP'])->save();

        $this->actingAs($this->hrUser)
            ->post(route('profile.totp.disable'), ['password' => 'Secret123!'])
            ->assertSessionHas('error');

        $this->assertNotNull($this->hrUser->fresh()->totp_secret);
    }

    public function test_notification_email_toggle_gates_outbound_mail_commands(): void
    {
        Mail::fake();
        config(['hims.credential_alert_email' => true]);

        // Disable notification emails via System Administration endpoint
        $this->actingAs($this->adminUser)
            ->patch(route('settings.notification-emails.update'), [
                'notification_emails_enabled' => '0',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertFalse(SystemSettings::notificationEmailsEnabled());

        // Seed an expiring credential for staff
        DB::table('employee_credentials')->insert([
            'credential_id' => (string) Str::uuid(),
            'employee_id' => $this->staffEmpId,
            'credential_type' => 'PRC License',
            'credential_number' => 'PRC-998877',
            'issuing_body' => 'PRC',
            'issue_date' => now()->subYears(2)->toDateString(),
            'expiry_date' => now()->addDays(10)->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Create an active supervisor so SendSupervisorDigest would send mail if enabled
        $supEmpId = $this->createEmployee('Ward', 'Supervisor', 'sup@hospital.test');
        $this->createUser('supervisor', $supEmpId);

        $this->artisan('hims:scan-credential-expiry')->assertExitCode(0);
        $this->artisan('hims:send-supervisor-digest')->assertExitCode(0);

        Mail::assertNothingSent();
        Mail::assertNotSent(SupervisorDigestMail::class);
    }

    public function test_admin_can_reset_user_two_factor_with_password_verification(): void
    {
        $this->staffUser->forceFill([
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'totp_consumed_counter' => 42,
            'two_factor_code' => '123456',
            'two_factor_expires_at' => now()->addMinutes(10),
        ])->save();

        // Wrong password is rejected and leaves TOTP intact
        $this->actingAs($this->adminUser)
            ->post(route('users.reset-2fa', $this->staffUser->id), [
                'current_admin_password' => 'WrongPassword!',
            ])
            ->assertSessionHasErrors('current_admin_password');

        $this->assertNotNull($this->staffUser->fresh()->totp_secret);

        // Correct admin password resets TOTP, OTP, and writes audit trail
        $this->actingAs($this->adminUser)
            ->post(route('users.reset-2fa', $this->staffUser->id), [
                'current_admin_password' => 'AdminSecret123!',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $refreshed = $this->staffUser->fresh();
        $this->assertNull($refreshed->totp_secret);
        $this->assertNull($refreshed->totp_consumed_counter);
        $this->assertNull($refreshed->two_factor_code);
        $this->assertNull($refreshed->two_factor_expires_at);

        $this->assertDatabaseHas('audit_trails', [
            'action' => 'admin_two_factor_reset',
            'resource_type' => 'users',
            'resource_id' => (string) $this->staffUser->id,
        ]);
    }

    public function test_integrations_page_ai_settings_and_gemini_health_test(): void
    {
        $this->actingAs($this->hrUser)
            ->get(route('integrations.index'))
            ->assertForbidden();

        $this->actingAs($this->adminUser)
            ->get(route('integrations.index'))
            ->assertOk()
            ->assertSee('AI &amp; Platform Integrations', false)
            ->assertSee('Test Active AI');

        $this->actingAs($this->adminUser)
            ->patch(route('integrations.ai-settings.update'), [
                'ai_include_comments' => '1',
                'ai_redact_names' => '0',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue(SystemSettings::aiIncludeComments());
        $this->assertFalse(SystemSettings::aiRedactNames());

        $fakeProvider = new class implements AiProvider
        {
            public function ask(string $prompt, array $history = [], ?string $scope = null): string
            {
                return 'OK';
            }
        };

        $fakeManager = $this->createMock(AiManager::class);
        $fakeManager->method('provider')->willReturn($fakeProvider);
        $this->app->instance(AiManager::class, $fakeManager);

        $this->actingAs($this->adminUser)
            ->postJson(route('integrations.gemini.test'))
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'message' => 'OK',
            ]);
    }

    public function test_system_connections_saves_encrypts_blocks_ssrf_and_tests_endpoints(): void
    {
        $this->actingAs($this->hrUser)
            ->get(route('system-connections.index'))
            ->assertForbidden();

        $this->actingAs($this->adminUser)
            ->get(route('system-connections.index'))
            ->assertOk()
            ->assertSee('System Connections');

        // SSRF / loopback URL must be rejected
        $this->actingAs($this->adminUser)
            ->post(route('system-connections.payroll.save'), [
                'base_url' => 'http://127.0.0.1:8080',
                'api_key' => 'secret-token',
                'timeout' => 30,
                'is_active' => 1,
            ])
            ->assertSessionHasErrors('base_url');

        // Valid public HTTPS Payroll connection saves with encrypted bearer token
        $this->actingAs($this->adminUser)
            ->post(route('system-connections.payroll.save'), [
                'base_url' => 'https://payroll.example.org',
                'api_key' => 'payroll-bearer-xyz',
                'timeout' => 25,
                'is_active' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $row = DB::table('system_integrations')->where('system_code', 'payroll')->first();
        $this->assertNotNull($row);
        $this->assertSame('https://payroll.example.org', $row->base_url);
        $this->assertNotSame('payroll-bearer-xyz', $row->api_key);
        $this->assertSame('payroll-bearer-xyz', Crypt::decryptString((string) $row->api_key));

        Http::fake([
            'https://payroll.example.org/*' => Http::response(['status' => 'ok'], 200),
        ]);

        $this->actingAs($this->adminUser)
            ->post(route('system-connections.payroll.test'))
            ->assertRedirect()
            ->assertSessionHas('success');

        Http::fake([
            'https://payroll.example.org/*' => Http::response([
                'status' => 'ok',
                'total_received' => 1,
                'created' => 1,
                'updated' => 0,
                'unchanged' => 0,
                'skipped' => 0,
                'issues' => [],
            ], 200),
        ]);

        $this->actingAs($this->adminUser)
            ->post(route('system-connections.payroll.test-dummy'))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($this->adminUser)
            ->getJson(route('performance.live-stats'))
            ->assertOk()
            ->assertJsonStructure([
                'active_cycles',
                'pending_reviews',
                'active_pips',
                'payroll_pending',
                'payroll_failed',
                'payroll_sent',
                'updated_at',
            ]);
    }

    public function test_audit_logs_filters_and_csv_export_with_formula_protection(): void
    {
        $this->actingAs($this->staffUser)
            ->get(route('audit-logs.index'))
            ->assertForbidden();

        // HR Manager can view audit logs, but CSV export on /audit-logs/export is admin-only
        $this->actingAs($this->hrUser)
            ->get(route('audit-logs.index'))
            ->assertOk();
        $this->actingAs($this->hrUser)
            ->get(route('audit-logs.export'))
            ->assertForbidden();

        // Record a payload starting with '=' to confirm CSV formula-injection neutralization
        $this->actingAs($this->adminUser);
        AuditTrail::record('custom_security_event', 'users', '=CMD|calc');

        $this->actingAs($this->adminUser)
            ->get(route('audit-logs.index', ['action' => 'custom_security_event']))
            ->assertOk()
            ->assertSee('custom_security_event');

        $response = $this->actingAs($this->adminUser)
            ->get(route('audit-logs.export', ['action' => 'custom_security_event']));

        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('custom_security_event', $csv);
        $this->assertStringContainsString("'=CMD|calc", $csv);
    }

    private function createEmployee(string $first, string $last, string $email): string
    {
        $id = (string) Str::uuid();
        DB::table('employees')->insert([
            'employee_id' => $id,
            'employee_code' => 'EMP-'.strtoupper(Str::random(6)),
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
            'department_id' => $this->deptId,
            'role_id' => $this->roleId,
            'hire_date' => now()->toDateString(),
            'employment_status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function createUser(string $role, ?string $employeeId, string $password = 'Secret123!'): User
    {
        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $role.'.'.Str::random(5).'@hospital.test',
            'password' => Hash::make($password),
            'role' => $role,
            'employee_id' => $employeeId,
            'is_active' => true,
        ]);
    }
}
