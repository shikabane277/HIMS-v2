<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\AuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Hr3AttendanceController extends Controller
{
    /**
     * Receive consolidated approved attendance snapshot from HR2 (WMS).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'batch_id' => ['required', 'string', 'max:100'],
            'schema_version' => ['nullable', 'integer', 'min:1'],
            'source' => ['nullable', 'string', 'max:50'],
            'sent_at' => ['nullable', 'date'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date'],
            'attendance' => ['required', 'array'],
            'attendance.*.core_employee_id' => ['required', 'string', 'max:100'],
            'attendance.*.employee_number' => ['nullable', 'string', 'max:100'],
            'attendance.*.work_email' => ['nullable', 'email', 'max:255'],
            'attendance.*.attendance_date' => ['required', 'date'],
            'attendance.*.check_in_at' => ['nullable', 'date'],
            'attendance.*.check_out_at' => ['nullable', 'date'],
            'attendance.*.status' => ['required', 'string', 'max:40'],
            'attendance.*.late_minutes' => ['nullable', 'integer', 'min:0'],
            'attendance.*.undertime_minutes' => ['nullable', 'integer', 'min:0'],
            'attendance.*.overtime_minutes' => ['nullable', 'integer', 'min:0'],
            'attendance.*.worked_minutes' => ['nullable', 'integer', 'min:0'],
            'attendance.*.night_minutes' => ['nullable', 'integer', 'min:0'],
            'attendance.*.shift_start_at' => ['nullable', 'date'],
            'attendance.*.shift_end_at' => ['nullable', 'date'],
        ]);

        $batchId = $validated['batch_id'];

        $existingBatch = DB::table('hr2_attendance_batches')
            ->where('batch_id', $batchId)
            ->first();

        if ($existingBatch && $existingBatch->status === 'processed') {
            $previous = json_decode((string) $existingBatch->response_payload, true);

            return response()->json(array_merge(
                is_array($previous) ? $previous : [],
                [
                    'ok' => true,
                    'idempotent' => true,
                    'batch_id' => $batchId,
                ]
            ), 200);
        }

        $result = DB::transaction(function () use ($validated, $batchId) {
            $employees = DB::table('employees')
                ->select('employee_id', 'employee_code', 'email')
                ->get();

            $byId = [];
            $byCode = [];
            $byEmail = [];

            foreach ($employees as $emp) {
                $byId[$emp->employee_id] = $emp->employee_id;
                if (! empty($emp->employee_code)) {
                    $byCode[strtoupper((string) $emp->employee_code)] = $emp->employee_id;
                }
                if (! empty($emp->email)) {
                    $byEmail[strtolower((string) $emp->email)] = $emp->employee_id;
                }
            }

            $received = count($validated['attendance']);
            $matched = 0;
            $unmatched = 0;
            $now = now();

            foreach ($validated['attendance'] as $row) {
                $coreId = trim((string) $row['core_employee_id']);
                $empNum = trim((string) ($row['employee_number'] ?? ''));
                $email = strtolower(trim((string) ($row['work_email'] ?? '')));

                $employeeId = $byId[$coreId]
                    ?? ($byCode[strtoupper($coreId)] ?? null)
                    ?? ($empNum !== '' ? ($byCode[strtoupper($empNum)] ?? null) : null)
                    ?? ($email !== '' ? ($byEmail[$email] ?? null) : null);

                if ($employeeId !== null) {
                    $matched++;
                } else {
                    $unmatched++;
                }

                $attendanceDate = Carbon::parse($row['attendance_date'])->toDateString();

                $recordData = [
                    'batch_id' => $batchId,
                    'employee_id' => $employeeId,
                    'employee_number' => $empNum !== '' ? $empNum : null,
                    'work_email' => $email !== '' ? $email : null,
                    'check_in_at' => ! empty($row['check_in_at']) ? Carbon::parse($row['check_in_at']) : null,
                    'check_out_at' => ! empty($row['check_out_at']) ? Carbon::parse($row['check_out_at']) : null,
                    'status' => strtolower(trim((string) $row['status'])),
                    'late_minutes' => (int) ($row['late_minutes'] ?? 0),
                    'undertime_minutes' => (int) ($row['undertime_minutes'] ?? 0),
                    'overtime_minutes' => (int) ($row['overtime_minutes'] ?? 0),
                    'worked_minutes' => (int) ($row['worked_minutes'] ?? 0),
                    'night_minutes' => (int) ($row['night_minutes'] ?? 0),
                    'shift_start_at' => ! empty($row['shift_start_at']) ? Carbon::parse($row['shift_start_at']) : null,
                    'shift_end_at' => ! empty($row['shift_end_at']) ? Carbon::parse($row['shift_end_at']) : null,
                    'raw_payload' => json_encode($row),
                    'updated_at' => $now,
                ];

                $existingRecord = DB::table('employee_attendance_records')
                    ->where('core_employee_id', $coreId)
                    ->where('attendance_date', $attendanceDate)
                    ->first();

                if ($existingRecord) {
                    DB::table('employee_attendance_records')
                        ->where('attendance_id', $existingRecord->attendance_id)
                        ->update($recordData);
                } else {
                    DB::table('employee_attendance_records')->insert(array_merge([
                        'attendance_id' => (string) Str::uuid(),
                        'core_employee_id' => $coreId,
                        'attendance_date' => $attendanceDate,
                        'created_at' => $now,
                    ], $recordData));
                }
            }

            $summary = [
                'ok' => true,
                'idempotent' => false,
                'batch_id' => $batchId,
                'period_start' => Carbon::parse($validated['period_start'])->toDateString(),
                'period_end' => Carbon::parse($validated['period_end'])->toDateString(),
                'records_received' => $received,
                'records_imported' => $matched,
                'records_unmatched' => $unmatched,
            ];

            DB::table('hr2_attendance_batches')->updateOrInsert(
                ['batch_id' => $batchId],
                [
                    'id' => (string) Str::uuid(),
                    'schema_version' => (int) ($validated['schema_version'] ?? 1),
                    'source' => (string) ($validated['source'] ?? 'hr2'),
                    'sent_at' => ! empty($validated['sent_at']) ? Carbon::parse($validated['sent_at']) : null,
                    'period_start' => $summary['period_start'],
                    'period_end' => $summary['period_end'],
                    'records_received' => $received,
                    'records_imported' => $matched,
                    'records_unmatched' => $unmatched,
                    'status' => 'processed',
                    'response_payload' => json_encode($summary),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );

            AuditTrail::record('hr2_attendance_received', 'hr2_attendance_batches', $batchId, afterState: $summary);

            return $summary;
        });

        return response()->json($result, 200);
    }
}
