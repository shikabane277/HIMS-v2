<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Hr2EmployeeReceiverTest extends TestCase
{
    use RefreshDatabase;

    private string $token = 'hr3_recv_test_token_987654321';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.hr2_receiver.token' => $this->token]);
    }

    public function test_bearer_token_authentication_is_enforced(): void
    {
        $this->postJson('/api/v1/hr3/employees', [])
            ->assertUnauthorized();

        $this->withToken('wrong-token')
            ->postJson('/api/v1/hr3/employees', [])
            ->assertUnauthorized();

        config(['services.hr2_receiver.token' => '']);
        $this->withToken($this->token)
            ->postJson('/api/v1/hr3/employees', [])
            ->assertStatus(503);
    }

    public function test_invalid_payload_returns_422(): void
    {
        $this->withToken($this->token)
            ->postJson('/api/v1/hr3/employees', [
                'batch_id' => 'batch-invalid',
            ])
            ->assertStatus(422);

        // Empty employees array with valid envelope is accepted cleanly
        $this->withToken($this->token)
            ->postJson('/api/v1/hr3/employees', [
                'batch_id' => 'batch-empty-ok',
                'schema_version' => 1,
                'source' => 'hr2',
                'sent_at' => '2026-12-11T09:00:00+08:00',
                'employees' => [],
            ])
            ->assertOk()
            ->assertJson(['status' => 'ok', 'received' => 0]);

        $this->withToken($this->token)
            ->postJson('/api/v1/hr3/employees', [
                'batch_id' => 'batch-bad-status',
                'schema_version' => 1,
                'source' => 'hr2',
                'sent_at' => '2026-12-11T09:00:00+08:00',
                'employees' => [
                    [
                        'core_employee_id' => 'HR3-EMP-999',
                        'employee_number' => 'EMP-999',
                        'employment_status' => 'invalid_status',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('employees.0.employment_status');
    }

    public function test_valid_batch_upserts_employees_departments_roles_and_is_idempotent(): void
    {
        $batchId = (string) Str::uuid();
        $payload = [
            'batch_id' => $batchId,
            'schema_version' => 1,
            'source' => 'hr2',
            'sent_at' => '2026-12-11T09:00:00+08:00',
            'employees' => [
                [
                    'core_employee_id' => 'HR3-EMP-001',
                    'employee_number' => 'HR-OFFICER-2026-0001',
                    'work_email' => 'john@example.org',
                    'first_name' => 'John',
                    'middle_name' => null,
                    'last_name' => 'Doe',
                    'suffix' => null,
                    'department_code' => 'HR',
                    'department_name' => 'Human Resources',
                    'position_code' => 'HR-OFFICER',
                    'position_title' => 'HR Officer',
                    'supervisor_core_employee_id' => null,
                    'supervisor_employee_number' => null,
                    'employment_status' => 'active',
                    'hire_date' => '2026-11-15',
                    'contact_number' => '09171234567',
                ],
                [
                    'core_employee_id' => 'HR3-EMP-002',
                    'employee_number' => 'HR-STAFF-2026-0002',
                    'work_email' => 'jane@example.org',
                    'first_name' => 'Jane',
                    'middle_name' => null,
                    'last_name' => 'Smith',
                    'suffix' => null,
                    'department_code' => 'HR',
                    'department_name' => 'Human Resources',
                    'position_code' => 'HR-STAFF',
                    'position_title' => 'HR Staff',
                    'supervisor_core_employee_id' => 'HR3-EMP-001',
                    'supervisor_employee_number' => 'HR-OFFICER-2026-0001',
                    'employment_status' => 'active',
                    'hire_date' => '2026-12-01',
                    'contact_number' => null,
                ],
            ],
        ];

        $this->withToken($this->token)
            ->postJson('/api/v1/hr3/employees', $payload)
            ->assertOk()
            ->assertJson([
                'status' => 'ok',
                'batch_id' => $batchId,
                'received' => 2,
                'created' => 2,
                'updated' => 0,
            ]);

        $john = DB::table('employees')->where('core_employee_id', 'HR3-EMP-001')->first();
        $jane = DB::table('employees')->where('core_employee_id', 'HR3-EMP-002')->first();

        $this->assertNotNull($john);
        $this->assertNotNull($jane);
        $this->assertSame('HR-OFFICER-2026-0001', $john->employee_code);
        $this->assertSame('09171234567', Crypt::decryptString((string) $john->phone));
        $this->assertTrue((bool) $john->is_people_manager);
        $this->assertSame($john->employee_id, $jane->supervisor_id);

        // Re-sending the exact same batch_id returns 200 status: duplicate without duplicating
        $this->withToken($this->token)
            ->postJson('/api/v1/hr3/employees', $payload)
            ->assertOk()
            ->assertJson([
                'status' => 'duplicate',
                'batch_id' => $batchId,
            ]);

        $this->assertSame(2, DB::table('employees')->count());
        $this->assertSame(1, DB::table('hr2_employee_sync_batches')->where('batch_id', $batchId)->count());
    }

    public function test_integer_ids_and_uppercase_status_are_normalized_without_422(): void
    {
        $batchId = (string) Str::uuid();
        $this->withToken($this->token)
            ->postJson('/api/v1/hr3/employees', [
                'batch_id' => $batchId,
                'schema_version' => 1,
                'source' => 'hr2',
                'employees' => [
                    [
                        'core_employee_id' => 101,
                        'employee_number' => 20260101,
                        'first_name' => 'Int',
                        'last_name' => 'Test',
                        'employment_status' => 'On-Leave',
                        'contact_number' => 9171234567,
                    ],
                    [
                        'core_employee_id' => null,
                        'employee_number' => 'EMP-NULL-CORE-1',
                        'first_name' => 'NullCore',
                        'last_name' => 'Staff',
                        'employment_status' => 'active',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJson([
                'status' => 'ok',
                'batch_id' => $batchId,
                'created' => 2,
            ]);

        $this->assertDatabaseHas('employees', [
            'core_employee_id' => '101',
            'employee_code' => '20260101',
            'employment_status' => 'on_leave',
        ]);
        $this->assertDatabaseHas('employees', [
            'core_employee_id' => 'EMP-NULL-CORE-1',
            'employee_code' => 'EMP-NULL-CORE-1',
            'employment_status' => 'active',
        ]);
    }
}
