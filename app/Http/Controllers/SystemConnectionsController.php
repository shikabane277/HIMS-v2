<?php

namespace App\Http\Controllers;

use App\Services\Hr2WmsIntegrationService;
use App\Services\HrIntegrationService;
use App\Services\PayrollRatingSyncService;
use App\Support\AuditTrail;
use App\Support\ReviewStatus;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SystemConnectionsController extends Controller
{
    public function index(Request $request, HrIntegrationService $hrService, PayrollRatingSyncService $payrollSync)
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $hr1 = $hrService->getConfig('hr1');
        $hr2 = $hrService->getConfig('hr2');
        $payroll = $this->getPayrollConfig();

        $payrollStats = [
            'configured' => $payrollSync->isConfigured(),
            'sent' => DB::table('performance_reviews')
                ->where('payroll_sync_status', PayrollRatingSyncService::SYNC_SENT)
                ->where('payroll_last_payload_status', 'final')
                ->count(),
            'pending' => DB::table('performance_reviews')
                ->where('status', ReviewStatus::FINISHED)
                ->whereNotNull('overall_score')
                ->where(function ($q) {
                    $q->whereIn('payroll_sync_status', [PayrollRatingSyncService::SYNC_NOT_SENT, PayrollRatingSyncService::SYNC_FAILED])
                        ->orWhereNull('payroll_sync_status');
                })
                ->count(),
            'failed' => DB::table('performance_reviews')
                ->where('payroll_sync_status', PayrollRatingSyncService::SYNC_FAILED)
                ->count(),
            'drafts' => DB::table('performance_reviews')
                ->where(function ($q) {
                    $q->where('status', '!=', ReviewStatus::FINISHED)
                        ->orWhereNull('overall_score');
                })
                ->count(),
            'total_reviews' => DB::table('performance_reviews')->count(),
        ];

        $hr2WmsStats = [
            'attendance_batches' => Schema::hasTable('hr2_attendance_batches') ? DB::table('hr2_attendance_batches')->count() : 0,
            'attendance_records' => Schema::hasTable('employee_attendance_records') ? DB::table('employee_attendance_records')->count() : 0,
            'outbound_sent' => Schema::hasTable('hr2_outbound_events') ? DB::table('hr2_outbound_events')->where('status', 'sent')->count() : 0,
            'outbound_failed' => Schema::hasTable('hr2_outbound_events') ? DB::table('hr2_outbound_events')->where('status', 'failed')->count() : 0,
        ];

        return view('admin.system-connections', compact('hr1', 'hr2', 'payroll', 'payrollStats', 'hr2WmsStats'));
    }

    public function saveHr1(Request $request, HrIntegrationService $hrService): RedirectResponse
    {
        return $this->saveHrSystem($request, $hrService, 'hr1');
    }

    public function saveHr2(Request $request, HrIntegrationService $hrService): RedirectResponse
    {
        return $this->saveHrSystem($request, $hrService, 'hr2');
    }

    public function syncHr1(Request $request, HrIntegrationService $hrService): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);
        $result = $hrService->sync('hr1');

        return back()->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function syncHr2(Request $request, HrIntegrationService $hrService): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);
        $result = $hrService->sync('hr2');

        return back()->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function syncHr2Attendance(Request $request, Hr2WmsIntegrationService $wms): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $validated = $request->validate([
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date'],
        ]);

        $result = $wms->triggerAttendanceSync(
            $validated['period_start'] ?? null,
            $validated['period_end'] ?? null
        );

        return back()->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function testHr1(Request $request, HrIntegrationService $hrService): RedirectResponse
    {
        return $this->testHrSystem($request, $hrService, 'hr1', '/credentials');
    }

    public function testHr2(Request $request, HrIntegrationService $hrService): RedirectResponse
    {
        return $this->testHrSystem($request, $hrService, 'hr2', '/competencies');
    }

    public function savePayroll(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $validated = $request->validate([
            'base_url' => [
                'required',
                'string',
                'max:255',
                function ($attribute, $value, $fail) {
                    if (! HrIntegrationService::isSafeUrl($value)) {
                        $fail('The base URL must be a valid public HTTPS address and cannot point to internal, private, or loopback targets.');
                    }
                },
            ],
            'api_key' => ['nullable', 'string', 'max:500'],
            'timeout' => ['nullable', 'integer', 'min:5', 'max:120'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $existing = Schema::hasTable('system_integrations')
            ? DB::table('system_integrations')->where('system_code', 'payroll')->first()
            : null;

        $updates = [
            'system_name' => 'Payroll & Benefits System (payroll.djnrmhs.com)',
            'description' => 'Receives final SPMS/IPCR performance ratings pushed from HR3.',
            'base_url' => rtrim(trim($validated['base_url']), '/'),
            'timeout' => (int) ($validated['timeout'] ?? 30),
            'is_active' => $request->boolean('is_active', true),
            'updated_at' => now(),
        ];

        $rawToken = trim((string) ($validated['api_key'] ?? ''));
        if ($rawToken !== '') {
            $updates['api_key'] = Crypt::encryptString($rawToken);
        }

        if ($existing) {
            DB::table('system_integrations')->where('system_code', 'payroll')->update($updates);
        } else {
            DB::table('system_integrations')->insert(array_merge([
                'integration_id' => (string) Str::uuid(),
                'system_code' => 'payroll',
                'api_key' => $updates['api_key'] ?? '',
                'last_sync_status' => 'idle',
                'last_sync_message' => 'Configured by System Administrator.',
                'synced_records_count' => 0,
                'created_at' => now(),
            ], $updates));
        }

        AuditTrail::record('system_connection_updated', 'system_integrations', 'payroll', afterState: [
            'base_url' => $updates['base_url'],
            'timeout' => $updates['timeout'],
            'is_active' => $updates['is_active'],
            'token_updated' => $rawToken !== '',
        ]);

        return back()->with('success', 'Payroll connection settings saved.');
    }

    public function syncPayroll(Request $request, PayrollRatingSyncService $payrollSync): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $force = $request->boolean('force');
        $lastPeriods = $request->boolean('all_periods') ? null : 2;
        $result = $payrollSync->syncPendingBatch($force, $lastPeriods);

        return back()->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function testPayroll(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $cfg = $this->getPayrollConfig();
        $baseUrl = trim((string) ($cfg['base_url'] ?? ''));
        $token = trim((string) ($cfg['api_key'] ?? ''));
        $timeout = max(5, (int) ($cfg['timeout'] ?? 30));

        if ($baseUrl === '' || $token === '') {
            return back()->with('error', 'Payroll connection is incomplete: set Base URL and Bearer Token first.');
        }

        if (! HrIntegrationService::isSafeUrl($baseUrl)) {
            return back()->with('error', 'Blocked Payroll test: Base URL must be a public HTTPS address.');
        }

        try {
            $endpoint = rtrim($baseUrl, '/').PayrollRatingSyncService::ENDPOINT_PATH;
            $response = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->post($endpoint, ['data' => []]);

            $ok = $response->status() === 200;
            $msg = $ok
                ? 'Payroll token check passed (HTTP 200).'
                : "Payroll check returned HTTP {$response->status()}.";

            AuditTrail::record('system_connection_tested', 'system_integrations', 'payroll', afterState: [
                'status' => $response->status(),
                'ok' => $ok,
            ]);

            return back()->with($ok ? 'success' : 'error', $msg);
        } catch (\Throwable $e) {
            return back()->with('error', 'Payroll test connection failed: '.Str::limit($e->getMessage(), 200));
        }
    }

    /**
     * Send a clearly marked dummy rating payload to Payroll for integration testing only.
     * Does not read or modify real employee performance_reviews rows.
     */
    public function sendDummyPayroll(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $cfg = $this->getPayrollConfig();
        $baseUrl = trim((string) ($cfg['base_url'] ?? ''));
        $token = trim((string) ($cfg['api_key'] ?? ''));
        $timeout = max(5, (int) ($cfg['timeout'] ?? 30));

        if ($baseUrl === '' || $token === '') {
            return back()->with('error', 'Payroll connection is incomplete: set Base URL and Bearer Token first.');
        }

        if (! HrIntegrationService::isSafeUrl($baseUrl)) {
            return back()->with('error', 'Blocked Payroll dummy test: Base URL must be a public HTTPS address.');
        }

        $dummyRef = 'TEST-DUMMY-'.now()->format('YmdHis');
        $payload = [
            'data' => [
                [
                    'employeeId' => 'TEST-DUMMY-001',
                    'ratingPeriod' => now()->year.'-1',
                    'periodStart' => now()->startOfYear()->toDateString(),
                    'periodEnd' => now()->startOfYear()->addMonths(6)->subDay()->toDateString(),
                    'numericalRating' => 4.50,
                    'adjectivalRating' => 'Outstanding',
                    'status' => 'final',
                    'approvedAt' => now()->toDateString(),
                    'reference' => $dummyRef,
                ],
            ],
        ];

        try {
            $endpoint = rtrim($baseUrl, '/').PayrollRatingSyncService::ENDPOINT_PATH;
            $response = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->post($endpoint, $payload);

            $ok = $response->status() === 200;
            $json = $response->json();
            $issues = is_array($json['issues'] ?? null) ? implode(' | ', $json['issues']) : '';
            $summary = is_array($json)
                ? sprintf(
                    'received=%d, created=%d, updated=%d, unchanged=%d, skipped=%d%s',
                    (int) ($json['total_received'] ?? 0),
                    (int) ($json['created'] ?? 0),
                    (int) ($json['updated'] ?? 0),
                    (int) ($json['unchanged'] ?? 0),
                    (int) ($json['skipped'] ?? 0),
                    $issues !== '' ? " ({$issues})" : ''
                )
                : Str::limit($response->body(), 150);

            AuditTrail::record('payroll_dummy_test_sent', 'system_integrations', 'payroll', afterState: [
                'reference' => $dummyRef,
                'status' => $response->status(),
                'ok' => $ok,
            ]);

            return back()->with($ok ? 'success' : 'error', $ok
                ? "Dummy test rating sent (HTTP 200, {$dummyRef}): {$summary}"
                : "Dummy test rating returned HTTP {$response->status()}: {$summary}");
        } catch (\Throwable $e) {
            return back()->with('error', 'Payroll dummy test failed: '.Str::limit($e->getMessage(), 200));
        }
    }

    private function saveHrSystem(Request $request, HrIntegrationService $hrService, string $systemCode): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $validated = $request->validate([
            'base_url' => [
                'nullable',
                'string',
                'max:255',
                function ($attribute, $value, $fail) {
                    if (! empty($value) && ! HrIntegrationService::isSafeUrl($value)) {
                        $fail('The base URL must be a valid public HTTPS address and cannot point to internal, private, or loopback network targets.');
                    }
                },
            ],
            'api_key' => ['nullable', 'string', 'max:500'],
            'timeout' => ['nullable', 'integer', 'min:5', 'max:120'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $hrService->updateConfig($systemCode, [
            'base_url' => $validated['base_url'] ?? '',
            'api_key' => $validated['api_key'] ?? null,
            'timeout' => (int) ($validated['timeout'] ?? 30),
            'is_active' => $request->boolean('is_active'),
        ]);

        return back()->with('success', strtoupper($systemCode).' connection settings updated.');
    }

    private function testHrSystem(Request $request, HrIntegrationService $hrService, string $systemCode, string $probePath): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $cfg = $hrService->getConfig($systemCode);
        $baseUrl = trim((string) ($cfg['base_url'] ?? ''));
        $apiKey = trim((string) ($cfg['api_key'] ?? ''));
        $timeout = max(5, (int) ($cfg['timeout'] ?? 30));

        if ($baseUrl === '') {
            return back()->with('error', strtoupper($systemCode).' Base URL is not configured.');
        }

        if (! HrIntegrationService::isSafeUrl($baseUrl)) {
            return back()->with('error', 'Blocked '.strtoupper($systemCode).' test: URL must be a public HTTPS address.');
        }

        try {
            $req = Http::acceptJson()->timeout($timeout);
            if ($apiKey !== '') {
                $req = $req->withToken($apiKey);
            }
            $response = $req->get(rtrim($baseUrl, '/').$probePath);
            $ok = $response->successful();

            AuditTrail::record('system_connection_tested', 'system_integrations', $systemCode, afterState: [
                'status' => $response->status(),
                'ok' => $ok,
            ]);

            return back()->with($ok ? 'success' : 'error', $ok
                ? strtoupper($systemCode)." endpoint responded HTTP {$response->status()}."
                : strtoupper($systemCode)." endpoint returned HTTP {$response->status()}.");
        } catch (\Throwable $e) {
            return back()->with('error', strtoupper($systemCode).' test connection failed: '.Str::limit($e->getMessage(), 200));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getPayrollConfig(): array
    {
        $row = Schema::hasTable('system_integrations')
            ? DB::table('system_integrations')->where('system_code', 'payroll')->first()
            : null;

        $envBaseUrl = trim((string) config('services.payroll.base_url', ''));
        $envToken = trim((string) config('services.payroll.token', ''));
        $envTimeout = (int) config('services.payroll.timeout', 30);

        $apiKey = $envToken;
        if ($row && ! empty($row->api_key)) {
            try {
                $apiKey = Crypt::decryptString((string) $row->api_key);
            } catch (\Throwable) {
                $apiKey = (string) $row->api_key;
            }
        }

        return [
            'integration_id' => $row->integration_id ?? null,
            'system_code' => 'payroll',
            'system_name' => $row->system_name ?? 'Payroll & Benefits System',
            'base_url' => ($row && ! empty($row->base_url)) ? $row->base_url : $envBaseUrl,
            'api_key' => $apiKey,
            'timeout' => ($row && ! empty($row->timeout)) ? (int) $row->timeout : ($envTimeout ?: 30),
            'is_active' => $row ? (bool) ($row->is_active ?? true) : true,
            'last_synced_at' => $row->last_synced_at ?? null,
            'last_sync_status' => $row->last_sync_status ?? 'idle',
            'last_sync_message' => $row->last_sync_message ?? null,
            'synced_records_count' => (int) ($row->synced_records_count ?? 0),
        ];
    }
}
