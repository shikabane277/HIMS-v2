<?php

namespace App\Services;

use App\Support\AuditTrail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Outbound integration service from HR3 (Performance Development) to HR2 (Workforce Management / WMS).
 *
 * Handles:
 * - Process 1: Triggering HR2 attendance push (`POST /api/v1/integrations/hr3/sync`) & summarizing received attendance
 * - Process 2: Pushing employee competency events (`POST /api/v1/integrations/hr3/competencies`)
 * - Process 3: Pushing employee training schedule events (`POST /api/v1/integrations/hr3/training`)
 * - Process 4: Fetching HR2 reference data (`GET /api/v1/integrations/hr3/reference-data`)
 */
class Hr2WmsIntegrationService
{
    public const COMPETENCY_EVENTS = [
        'competency.assigned',
        'competency.updated',
        'competency.revoked',
    ];

    public const TRAINING_EVENTS = [
        'training.scheduled',
        'training.updated',
        'training.completed',
        'training.cancelled',
    ];

    public function __construct(
        protected HrIntegrationService $hrIntegration
    ) {}

    /**
     * Resolve HR2 connection settings (DB first, then .env).
     *
     * @return array{base_url: string, token: string, timeout: int, is_active: bool}
     */
    public function getConnectionConfig(): array
    {
        $cfg = $this->hrIntegration->getConfig('hr2') ?? [];
        $baseUrl = rtrim(trim((string) ($cfg['base_url'] ?? '')), '/');
        $token = trim((string) ($cfg['api_key'] ?? ''));

        if ($token === '') {
            $token = trim((string) config('services.hr2.integration_token', ''));
        }

        return [
            'base_url' => $baseUrl,
            'token' => $token,
            'timeout' => max(5, (int) ($cfg['timeout'] ?? 30)),
            'is_active' => (bool) ($cfg['is_active'] ?? true),
        ];
    }

    public function isConfigured(): bool
    {
        $cfg = $this->getConnectionConfig();

        return $cfg['is_active'] && $cfg['base_url'] !== '' && $cfg['token'] !== '';
    }

    /**
     * Push a competency event to HR2 (`POST /api/v1/integrations/hr3/competencies`).
     *
     * @param  array<string, mixed>  $competency
     * @return array{success: bool, message: string, event_id?: string, status_code?: int|null}
     */
    public function pushCompetencyEvent(
        string $eventType,
        string $coreEmployeeId,
        array $competency,
        ?string $eventId = null,
        int $sourceVersion = 1
    ): array {
        if (! in_array($eventType, self::COMPETENCY_EVENTS, true)) {
            return ['success' => false, 'message' => "Unsupported competency event type: {$eventType}"];
        }

        $eventId = $eventId ?: 'evt_hr3_comp_'.Str::uuid();

        $payload = [
            'event_id' => $eventId,
            'event_type' => $eventType,
            'schema_version' => 1,
            'occurred_at' => now()->format('Y-m-d H:i:s'),
            'core_employee_id' => $coreEmployeeId,
            'source_version' => $sourceVersion,
            'competency' => [
                'competency_code' => (string) ($competency['competency_code'] ?? ''),
                'competency_name' => (string) ($competency['competency_name'] ?? ''),
                'proficiency_level' => (string) ($competency['proficiency_level'] ?? 'basic'),
                'effective_from' => $competency['effective_from'] ?? now()->toDateString(),
                'effective_to' => $competency['effective_to'] ?? null,
            ],
        ];

        return $this->dispatchEvent(
            channel: 'competency',
            eventType: $eventType,
            eventId: $eventId,
            coreEmployeeId: $coreEmployeeId,
            endpointPath: '/api/v1/integrations/hr3/competencies',
            payload: $payload
        );
    }

    /**
     * Look up an HR3 competency assessment and push it to HR2.
     */
    public function pushCompetencyAssessment(string $assessmentId, string $eventType = 'competency.assigned'): array
    {
        $row = DB::table('competency_assessments as ca')
            ->join('competencies as c', 'c.competency_id', '=', 'ca.competency_id')
            ->join('employees as e', 'e.employee_id', '=', 'ca.employee_id')
            ->where('ca.assessment_id', $assessmentId)
            ->select([
                'ca.assessment_id',
                'ca.current_proficiency',
                'ca.assessed_date',
                'ca.next_assessment_due',
                'c.competency_code',
                'c.competency_name',
                'e.employee_id',
                'e.employee_code',
            ])
            ->first();

        if (! $row) {
            return ['success' => false, 'message' => 'Competency assessment not found.'];
        }

        $coreEmployeeId = ! empty($row->employee_code) ? $row->employee_code : $row->employee_id;

        return $this->pushCompetencyEvent(
            eventType: $eventType,
            coreEmployeeId: (string) $coreEmployeeId,
            competency: [
                'competency_code' => $row->competency_code ?: $row->competency_name,
                'competency_name' => $row->competency_name,
                'proficiency_level' => $this->mapProficiencyLevel((int) $row->current_proficiency),
                'effective_from' => $row->assessed_date,
                'effective_to' => $row->next_assessment_due,
            ],
            eventId: 'evt_hr3_comp_'.$row->assessment_id.'_'.str_replace('.', '_', $eventType)
        );
    }

    /**
     * Push a training schedule event to HR2 (`POST /api/v1/integrations/hr3/training`).
     *
     * @param  array<string, mixed>  $training
     * @return array{success: bool, message: string, event_id?: string, status_code?: int|null}
     */
    public function pushTrainingEvent(
        string $eventType,
        string $coreEmployeeId,
        array $training,
        ?string $eventId = null,
        int $sourceVersion = 1
    ): array {
        if (! in_array($eventType, self::TRAINING_EVENTS, true)) {
            return ['success' => false, 'message' => "Unsupported training event type: {$eventType}"];
        }

        $eventId = $eventId ?: 'evt_hr3_train_'.Str::uuid();

        $payload = [
            'event_id' => $eventId,
            'event_type' => $eventType,
            'schema_version' => 1,
            'occurred_at' => now()->format('Y-m-d H:i:s'),
            'core_employee_id' => $coreEmployeeId,
            'source_version' => $sourceVersion,
            'training' => [
                'training_program_code' => (string) ($training['training_program_code'] ?? ''),
                'training_program_name' => (string) ($training['training_program_name'] ?? ''),
                'scheduled_date' => (string) ($training['scheduled_date'] ?? ''),
                'scheduled_start_time' => (string) ($training['scheduled_start_time'] ?? ''),
                'scheduled_end_time' => (string) ($training['scheduled_end_time'] ?? ''),
                'status' => (string) ($training['status'] ?? 'scheduled'),
                'notes' => $training['notes'] ?? null,
            ],
        ];

        return $this->dispatchEvent(
            channel: 'training',
            eventType: $eventType,
            eventId: $eventId,
            coreEmployeeId: $coreEmployeeId,
            endpointPath: '/api/v1/integrations/hr3/training',
            payload: $payload
        );
    }

    /**
     * Look up an HR3 training registration + session and push it to HR2.
     */
    public function pushTrainingRegistration(string $registrationId, string $eventType = 'training.scheduled'): array
    {
        $row = DB::table('training_registrations as tr')
            ->join('training_sessions as ts', 'ts.session_id', '=', 'tr.session_id')
            ->join('employees as e', 'e.employee_id', '=', 'tr.employee_id')
            ->where('tr.registration_id', $registrationId)
            ->select([
                'tr.registration_id',
                'tr.status as registration_status',
                'ts.session_code',
                'ts.title',
                'ts.session_date',
                'ts.start_time',
                'ts.end_time',
                'ts.description',
                'e.employee_id',
                'e.employee_code',
            ])
            ->first();

        if (! $row) {
            return ['success' => false, 'message' => 'Training registration not found.'];
        }

        $coreEmployeeId = ! empty($row->employee_code) ? $row->employee_code : $row->employee_id;

        $statusMap = [
            'training.scheduled' => 'scheduled',
            'training.updated' => 'scheduled',
            'training.completed' => 'completed',
            'training.cancelled' => 'cancelled',
        ];

        return $this->pushTrainingEvent(
            eventType: $eventType,
            coreEmployeeId: (string) $coreEmployeeId,
            training: [
                'training_program_code' => $row->session_code ?: $row->registration_id,
                'training_program_name' => $row->title,
                'scheduled_date' => Carbon::parse($row->session_date)->toDateString(),
                'scheduled_start_time' => substr((string) $row->start_time, 0, 5),
                'scheduled_end_time' => substr((string) $row->end_time, 0, 5),
                'status' => $statusMap[$eventType] ?? (string) $row->registration_status,
                'notes' => $row->description,
            ],
            eventId: 'evt_hr3_train_'.$row->registration_id.'_'.str_replace('.', '_', $eventType)
        );
    }

    /**
     * Ask HR2 to push its consolidated approved attendance snapshot to HR3 (`POST /api/v1/integrations/hr3/sync`).
     *
     * @return array{success: bool, message: string, status_code?: int|null, data?: array<string, mixed>}
     */
    public function triggerAttendanceSync(?string $periodStart = null, ?string $periodEnd = null): array
    {
        $periodStart = $periodStart ?: now()->startOfMonth()->toDateString();
        $periodEnd = $periodEnd ?: now()->toDateString();
        $eventId = 'evt_hr3_sync_'.Str::uuid();

        return $this->dispatchEvent(
            channel: 'sync',
            eventType: 'attendance.sync_requested',
            eventId: $eventId,
            coreEmployeeId: null,
            endpointPath: '/api/v1/integrations/hr3/sync',
            payload: [
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
            ]
        );
    }

    /**
     * Fetch HR2 reference data (`GET /api/v1/integrations/hr3/reference-data`).
     *
     * @return array{success: bool, message: string, status_code?: int|null, data?: array<string, mixed>}
     */
    public function fetchReferenceData(): array
    {
        $cfg = $this->getConnectionConfig();

        if (! $cfg['is_active']) {
            return ['success' => false, 'message' => 'HR2 integration is disabled.'];
        }

        if ($cfg['base_url'] === '' || $cfg['token'] === '') {
            return ['success' => false, 'message' => 'HR2 base URL or integration token is not configured.'];
        }

        if (! HrIntegrationService::isSafeUrl($cfg['base_url'])) {
            return ['success' => false, 'message' => 'HR2 base URL failed SSRF security checks.'];
        }

        $url = $cfg['base_url'].'/api/v1/integrations/hr3/reference-data';

        try {
            $response = Http::timeout($cfg['timeout'])
                ->acceptJson()
                ->withToken($cfg['token'])
                ->get($url);

            if (! $response->successful()) {
                return [
                    'success' => false,
                    'status_code' => $response->status(),
                    'message' => 'HR2 reference-data returned HTTP '.$response->status(),
                ];
            }

            return [
                'success' => true,
                'status_code' => $response->status(),
                'message' => 'HR2 reference data fetched successfully.',
                'data' => $response->json() ?? [],
            ];
        } catch (\Throwable $e) {
            Log::warning('HR2 reference-data request failed: '.$e->getMessage());

            return [
                'success' => false,
                'status_code' => null,
                'message' => 'Failed connecting to HR2: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Consolidate received HR2 attendance records for an employee over a review period (Process 1 & 4).
     *
     * @return array<string, int|float>
     */
    public function getEmployeeAttendanceSummary(string $employeeId, string $periodStart, string $periodEnd): array
    {
        $rows = DB::table('employee_attendance_records')
            ->where('employee_id', $employeeId)
            ->whereBetween('attendance_date', [$periodStart, $periodEnd])
            ->get();

        $totalDays = $rows->count();
        $presentDays = $rows->where('status', 'present')->count();
        $absentDays = $rows->where('status', 'absent')->count();
        $lateDays = $rows->where('late_minutes', '>', 0)->count();

        return [
            'total_days' => $totalDays,
            'present_days' => $presentDays,
            'absent_days' => $absentDays,
            'late_days' => $lateDays,
            'late_minutes' => (int) $rows->sum('late_minutes'),
            'undertime_minutes' => (int) $rows->sum('undertime_minutes'),
            'overtime_minutes' => (int) $rows->sum('overtime_minutes'),
            'worked_minutes' => (int) $rows->sum('worked_minutes'),
            'night_minutes' => (int) $rows->sum('night_minutes'),
            'punctuality_rate' => $presentDays > 0
                ? round((($presentDays - $lateDays) / $presentDays) * 100, 2)
                : 0.0,
        ];
    }

    /**
     * Dispatch an outbound POST to HR2 and record the result in `hr2_outbound_events`.
     *
     * @param  array<string, mixed>  $payload
     * @return array{success: bool, message: string, event_id: string, status_code: int|null, data?: array<string, mixed>}
     */
    protected function dispatchEvent(
        string $channel,
        string $eventType,
        string $eventId,
        ?string $coreEmployeeId,
        string $endpointPath,
        array $payload
    ): array {
        $cfg = $this->getConnectionConfig();
        $now = now();

        if (! $cfg['is_active']) {
            $this->logOutboundEvent($eventId, $channel, $eventType, $coreEmployeeId, $endpointPath, $payload, 'failed', null, 'HR2 integration is disabled.');

            return [
                'success' => false,
                'event_id' => $eventId,
                'status_code' => null,
                'message' => 'HR2 integration is disabled.',
            ];
        }

        if ($cfg['base_url'] === '' || $cfg['token'] === '') {
            $this->logOutboundEvent($eventId, $channel, $eventType, $coreEmployeeId, $endpointPath, $payload, 'failed', null, 'HR2 base URL or integration token is not configured.');

            return [
                'success' => false,
                'event_id' => $eventId,
                'status_code' => null,
                'message' => 'HR2 base URL or integration token is not configured.',
            ];
        }

        if (! HrIntegrationService::isSafeUrl($cfg['base_url'])) {
            $this->logOutboundEvent($eventId, $channel, $eventType, $coreEmployeeId, $endpointPath, $payload, 'failed', null, 'HR2 base URL failed SSRF security checks.');

            return [
                'success' => false,
                'event_id' => $eventId,
                'status_code' => null,
                'message' => 'HR2 base URL failed SSRF security checks. Only public HTTPS URLs are allowed.',
            ];
        }

        $url = $cfg['base_url'].$endpointPath;

        try {
            $response = Http::timeout($cfg['timeout'])
                ->acceptJson()
                ->withToken($cfg['token'])
                ->post($url, $payload);

            $status = $response->status();
            $body = Str::limit($response->body(), 2000);

            if ($response->successful()) {
                $this->logOutboundEvent($eventId, $channel, $eventType, $coreEmployeeId, $url, $payload, 'sent', $status, $body, $now);
                AuditTrail::record('hr2_outbound_event_sent', 'hr2_outbound_events', $eventId, afterState: [
                    'channel' => $channel,
                    'event_type' => $eventType,
                    'http_status' => $status,
                ]);

                return [
                    'success' => true,
                    'event_id' => $eventId,
                    'status_code' => $status,
                    'message' => "HR2 {$channel} event delivered (HTTP {$status}).",
                    'data' => $response->json() ?? [],
                ];
            }

            $this->logOutboundEvent($eventId, $channel, $eventType, $coreEmployeeId, $url, $payload, 'failed', $status, $body);

            return [
                'success' => false,
                'event_id' => $eventId,
                'status_code' => $status,
                'message' => "HR2 {$channel} endpoint returned HTTP {$status}.",
            ];
        } catch (\Throwable $e) {
            Log::warning("HR2 {$channel} push failed: ".$e->getMessage());
            $this->logOutboundEvent($eventId, $channel, $eventType, $coreEmployeeId, $url, $payload, 'failed', null, $e->getMessage());

            return [
                'success' => false,
                'event_id' => $eventId,
                'status_code' => null,
                'message' => 'Failed connecting to HR2: '.$e->getMessage(),
            ];
        }
    }

    protected function logOutboundEvent(
        string $eventId,
        string $channel,
        string $eventType,
        ?string $coreEmployeeId,
        string $endpoint,
        array $payload,
        string $status,
        ?int $httpStatus,
        ?string $responseBody,
        ?\Illuminate\Support\Carbon $sentAt = null
    ): void {
        $now = now();
        $existing = DB::table('hr2_outbound_events')->where('event_id', $eventId)->first();

        if ($existing) {
            DB::table('hr2_outbound_events')->where('event_id', $eventId)->update([
                'status' => $status,
                'http_status' => $httpStatus,
                'response_body' => $responseBody,
                'attempts' => ((int) $existing->attempts) + 1,
                'sent_at' => $sentAt ?? $existing->sent_at,
                'updated_at' => $now,
            ]);

            return;
        }

        DB::table('hr2_outbound_events')->insert([
            'id' => (string) Str::uuid(),
            'event_id' => $eventId,
            'channel' => $channel,
            'event_type' => $eventType,
            'core_employee_id' => $coreEmployeeId,
            'endpoint' => $endpoint,
            'payload' => json_encode($payload),
            'status' => $status,
            'http_status' => $httpStatus,
            'response_body' => $responseBody,
            'attempts' => 1,
            'sent_at' => $sentAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    protected function mapProficiencyLevel(int $score): string
    {
        return match (true) {
            $score >= 5 => 'master',
            $score === 4 => 'expert',
            $score === 3 => 'advanced',
            $score === 2 => 'intermediate',
            default => 'basic',
        };
    }
}
