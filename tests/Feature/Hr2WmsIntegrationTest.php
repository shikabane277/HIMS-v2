<?php

namespace Tests\Feature;

use App\Services\Hr2WmsIntegrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class Hr2WmsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function seedDepartmentRoleAndEmployee(string $code = 'HR3-EMP-001', string $email = 'john@example.org'): string
    {
        $deptId = (string) Str::uuid();
        DB::table('departments')->insert([
            'department_id' => $deptId,
            'name' => 'Nursing '.$code,
            'department_code' => 'NUR-'.Str::random(4),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $roleId,
            'role_name' => 'Nurse '.$code,
            'role_slug' => 'nurse-'.Str::lower(Str::random(5)),
            'department_id' => $deptId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $employeeId = (string) Str::uuid();
        DB::table('employees')->insert([
            'employee_id' => $employeeId,
            'employee_code' => $code,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => $email,
            'department_id' => $deptId,
            'role_id' => $roleId,
            'hire_date' => '2025-01-01',
            'employment_status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $employeeId;
    }

    public function test_attendance_receiver_returns_503_when_token_is_not_configured(): void
    {
        config()->set('services.hr3_receiver.token', '');

        $response = $this->postJson('/api/v1/hr3/attendance', []);

        $response->assertStatus(503);
    }

    public function test_attendance_receiver_returns_401_when_token_is_missing_or_invalid(): void
    {
        config()->set('services.hr3_receiver.token', 'secret-receiver-token');

        $this->postJson('/api/v1/hr3/attendance', [])->assertStatus(401);

        $this->withToken('wrong-token')
            ->postJson('/api/v1/hr3/attendance', [])
            ->assertStatus(401);
    }

    public function test_attendance_receiver_imports_records_and_is_idempotent_by_batch_id(): void
    {
        config()->set('services.hr3_receiver.token', 'secret-receiver-token');
        $employeeId = $this->seedDepartmentRoleAndEmployee('HR3-EMP-001', 'john@example.org');

        $payload = [
            'batch_id' => '9eced7c7-1111-2222-3333-444444444444',
            'schema_version' => 1,
            'source' => 'hr2',
            'sent_at' => '2026-12-11T09:00:00+08:00',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'attendance' => [
                [
                    'core_employee_id' => 'HR3-EMP-001',
                    'employee_number' => 'HR-OFFICER-2026-0001',
                    'work_email' => 'john@example.org',
                    'attendance_date' => '2026-12-01',
                    'check_in_at' => '2026-12-01T08:00:00+08:00',
                    'check_out_at' => '2026-12-01T17:00:00+08:00',
                    'status' => 'present',
                    'late_minutes' => 0,
                    'undertime_minutes' => 0,
                    'overtime_minutes' => 0,
                    'worked_minutes' => 480,
                    'night_minutes' => 0,
                    'shift_start_at' => '2026-12-01T08:00:00+08:00',
                    'shift_end_at' => '2026-12-01T17:00:00+08:00',
                ],
                [
                    'core_employee_id' => 'HR3-EMP-001',
                    'work_email' => 'john@example.org',
                    'attendance_date' => '2026-12-02',
                    'status' => 'present',
                    'late_minutes' => 15,
                    'worked_minutes' => 465,
                ],
                [
                    'core_employee_id' => 'UNKNOWN-999',
                    'work_email' => 'unknown@example.org',
                    'attendance_date' => '2026-12-01',
                    'status' => 'present',
                    'worked_minutes' => 480,
                ],
            ],
        ];

        $first = $this->withToken('secret-receiver-token')
            ->postJson('/api/v1/hr3/attendance', $payload);

        $first->assertOk()
            ->assertJson([
                'ok' => true,
                'idempotent' => false,
                'batch_id' => '9eced7c7-1111-2222-3333-444444444444',
                'records_received' => 3,
                'records_imported' => 2,
                'records_unmatched' => 1,
            ]);

        $this->assertDatabaseCount('employee_attendance_records', 3);
        $this->assertDatabaseHas('employee_attendance_records', [
            'core_employee_id' => 'HR3-EMP-001',
            'employee_id' => $employeeId,
            'attendance_date' => '2026-12-02',
            'late_minutes' => 15,
        ]);

        // Re-sending the same batch_id returns idempotent=true and does not duplicate
        $second = $this->withToken('secret-receiver-token')
            ->postJson('/api/v1/hr3/attendance', $payload);

        $second->assertOk()
            ->assertJson([
                'ok' => true,
                'idempotent' => true,
                'batch_id' => '9eced7c7-1111-2222-3333-444444444444',
            ]);

        $this->assertDatabaseCount('employee_attendance_records', 3);

        // Verify summary consolidation
        $summary = app(Hr2WmsIntegrationService::class)
            ->getEmployeeAttendanceSummary($employeeId, '2026-12-01', '2026-12-31');

        $this->assertSame(2, $summary['total_days']);
        $this->assertSame(2, $summary['present_days']);
        $this->assertSame(1, $summary['late_days']);
        $this->assertSame(15, $summary['late_minutes']);
        $this->assertSame(945, $summary['worked_minutes']);
        $this->assertSame(50.0, $summary['punctuality_rate']);
    }

    public function test_outbound_competency_training_sync_and_reference_data_calls(): void
    {
        config()->set('services.hr2.base_url', 'https://hr2.example.org');
        config()->set('services.hr2.api_key', 'hr3-integration-secret');
        config()->set('services.hr2.integration_token', 'hr3-integration-secret');

        Http::fake([
            'https://hr2.example.org/api/v1/integrations/hr3/competencies' => Http::response(['ok' => true], 200),
            'https://hr2.example.org/api/v1/integrations/hr3/training' => Http::response(['ok' => true], 200),
            'https://hr2.example.org/api/v1/integrations/hr3/sync' => Http::response(['pushed' => 12], 200),
            'https://hr2.example.org/api/v1/integrations/hr3/reference-data' => Http::response(['departments' => []], 200),
        ]);

        $service = app(Hr2WmsIntegrationService::class);

        $compResult = $service->pushCompetencyEvent(
            'competency.assigned',
            'HR3-EMP-001',
            [
                'competency_code' => 'ICU-CERT',
                'competency_name' => 'Intensive Care Unit Certification',
                'proficiency_level' => 'advanced',
                'effective_from' => '2026-12-01',
                'effective_to' => null,
            ],
            'evt_hr3_comp_001'
        );
        $this->assertTrue($compResult['success']);

        $trainResult = $service->pushTrainingEvent(
            'training.scheduled',
            'HR3-EMP-001',
            [
                'training_program_code' => 'BLS-2026',
                'training_program_name' => 'Basic Life Support Training',
                'scheduled_date' => '2026-12-15',
                'scheduled_start_time' => '09:00',
                'scheduled_end_time' => '16:00',
                'status' => 'scheduled',
                'notes' => 'Mandatory for all clinical staff',
            ],
            'evt_hr3_train_001'
        );
        $this->assertTrue($trainResult['success']);

        $syncResult = $service->triggerAttendanceSync('2026-12-01', '2026-12-31');
        $this->assertTrue($syncResult['success']);

        $refResult = $service->fetchReferenceData();
        $this->assertTrue($refResult['success']);

        $this->assertDatabaseHas('hr2_outbound_events', [
            'event_id' => 'evt_hr3_comp_001',
            'channel' => 'competency',
            'status' => 'sent',
            'http_status' => 200,
        ]);
        $this->assertDatabaseHas('hr2_outbound_events', [
            'event_id' => 'evt_hr3_train_001',
            'channel' => 'training',
            'status' => 'sent',
            'http_status' => 200,
        ]);

        Http::assertSentCount(4);
    }
}
