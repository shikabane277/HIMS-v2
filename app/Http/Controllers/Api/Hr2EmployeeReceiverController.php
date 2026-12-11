<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AuditTrail;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Inbound receiver for HR2 (Workforce Management) employee master data reconciliation.
 *
 * Mounted at `POST /api/v1/hr3/employees` and authenticated via `Authorization: Bearer <HR3_RECEIVER_TOKEN>`.
 */
class Hr2EmployeeReceiverController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $raw = $request->all();
        foreach (['batch_id', 'source', 'sent_at'] as $topKey) {
            if (isset($raw[$topKey]) && is_scalar($raw[$topKey])) {
                $raw[$topKey] = (string) $raw[$topKey];
            }
        }

        if (isset($raw['employees']) && is_array($raw['employees'])) {
            $stringKeys = [
                'core_employee_id', 'employee_number', 'work_email', 'first_name',
                'middle_name', 'last_name', 'suffix', 'department_code', 'department_name',
                'position_code', 'position_title', 'supervisor_core_employee_id',
                'supervisor_employee_number', 'contact_number', 'hire_date',
            ];
            foreach ($raw['employees'] as $idx => $emp) {
                if (! is_array($emp)) {
                    continue;
                }
                foreach ($stringKeys as $k) {
                    if (array_key_exists($k, $emp) && is_scalar($emp[$k])) {
                        $val = trim((string) $emp[$k]);
                        $raw['employees'][$idx][$k] = $val === '' ? null : $val;
                    }
                }
                if (empty($raw['employees'][$idx]['core_employee_id'])) {
                    $fallbackCore = $emp['id'] ?? $emp['employee_id'] ?? $raw['employees'][$idx]['employee_number'] ?? null;
                    if ($fallbackCore !== null && is_scalar($fallbackCore) && trim((string) $fallbackCore) !== '') {
                        $raw['employees'][$idx]['core_employee_id'] = trim((string) $fallbackCore);
                    }
                }
                if (isset($emp['employment_status']) && is_scalar($emp['employment_status'])) {
                    $normalized = strtolower(trim((string) $emp['employment_status']));
                    $normalized = str_replace([' ', '-'], '_', $normalized);
                    $normalized = match ($normalized) {
                        'regular', 'probationary', 'contractual', 'casual', 'permanent', 'temporary', 'job_order', 'employed' => 'active',
                        'resigned', 'retired', 'separated', 'dismissed', 'awol', 'end_of_contract' => 'terminated',
                        'suspended', 'disabled' => 'inactive',
                        'leave', 'maternity_leave', 'sick_leave' => 'on_leave',
                        default => $normalized,
                    };
                    $raw['employees'][$idx]['employment_status'] = $normalized;
                }
            }
        }

        $validator = Validator::make($raw, [
            'batch_id' => ['required', 'string', 'max:100'],
            'schema_version' => ['nullable', 'numeric', 'min:1'],
            'source' => ['nullable', 'string', 'max:50'],
            'sent_at' => ['nullable', 'string', 'max:64'],
            'employees' => ['present', 'array', 'max:5000'],
            'employees.*.core_employee_id' => ['nullable', 'string', 'max:64'],
            'employees.*.employee_number' => ['required', 'string', 'max:64'],
            'employees.*.work_email' => ['nullable', 'string', 'max:255'],
            'employees.*.first_name' => ['nullable', 'string', 'max:100'],
            'employees.*.middle_name' => ['nullable', 'string', 'max:100'],
            'employees.*.last_name' => ['nullable', 'string', 'max:100'],
            'employees.*.suffix' => ['nullable', 'string', 'max:30'],
            'employees.*.department_code' => ['nullable', 'string', 'max:50'],
            'employees.*.department_name' => ['nullable', 'string', 'max:150'],
            'employees.*.position_code' => ['nullable', 'string', 'max:50'],
            'employees.*.position_title' => ['nullable', 'string', 'max:200'],
            'employees.*.supervisor_core_employee_id' => ['nullable', 'string', 'max:64'],
            'employees.*.supervisor_employee_number' => ['nullable', 'string', 'max:64'],
            'employees.*.employment_status' => ['required', 'string', Rule::in(['active', 'inactive', 'on_leave', 'terminated'])],
            'employees.*.hire_date' => ['nullable', 'string', 'max:64'],
            'employees.*.contact_number' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            $errors = $validator->errors()->toArray();
            try {
                DB::table('system_settings')->updateOrInsert(
                    ['key' => 'hr2_last_422_debug'],
                    [
                        'value' => json_encode([
                            'at' => now()->toIso8601String(),
                            'batch_id' => $raw['batch_id'] ?? null,
                            'errors' => $errors,
                        ]),
                        'updated_at' => now(),
                    ]
                );
            } catch (\Throwable) {
            }
            error_log('HR2_EMPLOYEE_PUSH_422: '.json_encode([
                'batch_id' => $raw['batch_id'] ?? null,
                'errors' => $errors,
            ]));
            Log::warning('HR2 employee push validation failed', [
                'batch_id' => $raw['batch_id'] ?? null,
                'errors' => $errors,
            ]);

            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        $batchId = trim((string) $validated['batch_id']);

        if (DB::table('hr2_employee_sync_batches')->where('batch_id', $batchId)->exists()) {
            return response()->json([
                'status' => 'duplicate',
                'batch_id' => $batchId,
                'message' => 'Batch already processed.',
            ], 200);
        }

        $items = $validated['employees'];
        $created = 0;
        $updated = 0;

        DB::transaction(function () use ($validated, $batchId, $items, &$created, &$updated) {
            $supervisorLinks = [];

            foreach ($items as $emp) {
                $deptName = trim((string) ($emp['department_name'] ?? '')) ?: 'General';
                $posTitle = trim((string) ($emp['position_title'] ?? '')) ?: 'Staff';
                $departmentId = $this->resolveOrCreateDepartment(
                    $emp['department_code'] ?? null,
                    $deptName
                );
                $roleId = $this->resolveOrCreateRole(
                    $emp['position_code'] ?? null,
                    $posTitle,
                    $departmentId
                );

                $coreId = ! empty($emp['core_employee_id']) ? trim((string) $emp['core_employee_id']) : null;
                $empCode = Str::limit(trim((string) $emp['employee_number']), 30, '');
                $rawEmail = strtolower(trim((string) ($emp['work_email'] ?? '')));
                $email = ($rawEmail !== '' && filter_var($rawEmail, FILTER_VALIDATE_EMAIL))
                    ? $rawEmail
                    : strtolower($empCode).'@hr2.local';

                $existing = DB::table('employees')
                    ->where(function ($q) use ($coreId, $empCode, $email) {
                        if ($coreId !== null) {
                            $q->where('core_employee_id', $coreId)
                                ->orWhere('employee_code', $empCode)
                                ->orWhere('email', $email);
                        } else {
                            $q->where('employee_code', $empCode)
                                ->orWhere('email', $email);
                        }
                    })
                    ->first();

                $phoneEncrypted = ! empty($emp['contact_number'])
                    ? Crypt::encryptString(trim((string) $emp['contact_number']))
                    : null;

                $hireDate = now()->toDateString();
                if (! empty($emp['hire_date'])) {
                    try {
                        $hireDate = Carbon::parse($emp['hire_date'])->toDateString();
                    } catch (\Throwable) {
                    }
                }

                $record = [
                    'core_employee_id' => $coreId,
                    'employee_code' => $empCode,
                    'first_name' => trim((string) ($emp['first_name'] ?? '')) ?: 'Staff',
                    'last_name' => trim((string) ($emp['last_name'] ?? '')) ?: $empCode,
                    'email' => $email,
                    'department_id' => $departmentId,
                    'role_id' => $roleId,
                    'position_title' => $posTitle,
                    'hire_date' => $hireDate,
                    'employment_status' => strtolower(trim((string) $emp['employment_status'])),
                    'updated_at' => now(),
                ];

                if ($phoneEncrypted !== null) {
                    $record['phone'] = $phoneEncrypted;
                }

                if ($existing) {
                    $employeeUuid = $existing->employee_id;
                    DB::table('employees')->where('employee_id', $employeeUuid)->update($record);
                    $updated++;
                } else {
                    $employeeUuid = (string) Str::uuid();
                    DB::table('employees')->insert(array_merge($record, [
                        'employee_id' => $employeeUuid,
                        'created_at' => now(),
                    ]));
                    $created++;
                }

                if (! empty($emp['supervisor_core_employee_id']) || ! empty($emp['supervisor_employee_number'])) {
                    $supervisorLinks[] = [
                        'employee_id' => $employeeUuid,
                        'sup_core' => $emp['supervisor_core_employee_id'] ?? null,
                        'sup_num' => $emp['supervisor_employee_number'] ?? null,
                    ];
                }
            }

            foreach ($supervisorLinks as $link) {
                $supUuid = DB::table('employees')
                    ->when(! empty($link['sup_core']), fn ($q) => $q->where('core_employee_id', trim((string) $link['sup_core'])))
                    ->when(empty($link['sup_core']) && ! empty($link['sup_num']), fn ($q) => $q->where('employee_code', trim((string) $link['sup_num'])))
                    ->value('employee_id');

                if ($supUuid && $supUuid !== $link['employee_id']) {
                    DB::table('employees')->where('employee_id', $link['employee_id'])->update([
                        'supervisor_id' => $supUuid,
                        'updated_at' => now(),
                    ]);
                    DB::table('employees')->where('employee_id', $supUuid)->update([
                        'is_people_manager' => true,
                        'updated_at' => now(),
                    ]);
                }
            }

            $sentAt = null;
            if (! empty($validated['sent_at'])) {
                try {
                    $sentAt = Carbon::parse($validated['sent_at']);
                } catch (\Throwable) {
                }
            }

            DB::table('hr2_employee_sync_batches')->insert([
                'batch_id' => $batchId,
                'source' => strtolower(trim((string) ($validated['source'] ?? 'hr2'))),
                'schema_version' => (int) ($validated['schema_version'] ?? 1),
                'sent_at' => $sentAt,
                'received_count' => count($items),
                'created_count' => $created,
                'updated_count' => $updated,
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        AuditTrail::record('hr2_employee_batch_received', 'employees', $batchId, afterState: [
            'source' => $validated['source'] ?? 'hr2',
            'received' => count($items),
            'created' => $created,
            'updated' => $updated,
        ]);

        return response()->json([
            'status' => 'ok',
            'reference' => $batchId,
            'batch_id' => $batchId,
            'received' => count($items),
            'created' => $created,
            'updated' => $updated,
        ], 200);
    }

    private function resolveOrCreateDepartment(?string $code, string $name): string
    {
        $cleanName = trim($name);
        $cleanCode = $code !== null ? strtoupper(trim($code)) : null;

        $existing = DB::table('departments')
            ->when($cleanCode, fn ($q) => $q->where('department_code', $cleanCode))
            ->orWhere('name', $cleanName)
            ->value('department_id');

        if ($existing) {
            return (string) $existing;
        }

        $deptId = (string) Str::uuid();
        DB::table('departments')->insert([
            'department_id' => $deptId,
            'name' => $cleanName,
            'department_code' => $cleanCode ? Str::limit($cleanCode, 20, '') : null,
            'is_clinical' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $deptId;
    }

    private function resolveOrCreateRole(?string $code, string $title, string $departmentId): string
    {
        $cleanTitle = trim($title);
        $slug = Str::limit(Str::slug($code ?: $cleanTitle), 50, '') ?: 'role-'.Str::lower(Str::random(6));

        $existing = DB::table('roles')
            ->where('role_slug', $slug)
            ->orWhere('role_name', $cleanTitle)
            ->value('role_id');

        if ($existing) {
            return (string) $existing;
        }

        $roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $roleId,
            'role_name' => Str::limit($cleanTitle, 100, ''),
            'role_slug' => $slug,
            'department_id' => $departmentId,
            'is_clinical' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $roleId;
    }
}
