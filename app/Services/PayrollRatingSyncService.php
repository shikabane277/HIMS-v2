<?php

namespace App\Services;

use App\Support\AuditTrail;
use App\Support\ReviewStatus;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Pushes final SPMS/IPCR performance ratings (and corrections / cancellations)
 * from HR3 to the Payroll & Benefits integration endpoint.
 */
class PayrollRatingSyncService
{
    public const SYNC_NOT_SENT = 'not_sent';

    public const SYNC_SENT = 'sent';

    public const SYNC_FAILED = 'failed';

    public const ENDPOINT_PATH = '/api/integration/hr3/performance-ratings';

    public const MAX_BATCH_SIZE = 2000;

    /**
     * Determine whether Payroll integration has both URL and token configured.
     */
    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && $this->token() !== '';
    }

    /**
     * Push a single review when finalized, updated while final, or withdrawn.
     *
     * @return array{success: bool, sent: int, failed: int, skipped: int, status_code: int|null, message: string}
     */
    public function syncReview(string $reviewId, bool $cancelled = false): array
    {
        $row = $this->baseReviewQuery()
            ->where('pr.review_id', $reviewId)
            ->first();

        if (! $row) {
            return $this->summary(false, 0, 0, 0, null, 'Performance review not found.');
        }

        if (! $cancelled && ($row->status !== ReviewStatus::FINISHED || $row->overall_score === null)) {
            return $this->summary(true, 0, 0, 0, null, 'Review is not final; skipped Payroll push.');
        }

        if ($this->baseUrl() === '' && $this->token() === '') {
            return $this->summary(true, 0, 0, 0, null, 'Payroll integration is not configured.');
        }

        return $this->dispatchRows([$row], $cancelled ? 'cancelled' : 'final');
    }

    /**
     * Push unsent/failed (or all) final ratings from recent rating periods in batches of up to 2,000.
     *
     * @return array{success: bool, sent: int, failed: int, skipped: int, status_code: int|null, message: string}
     */
    public function syncPendingBatch(bool $forceResend = false, ?int $lastPeriods = 2): array
    {
        if ($this->baseUrl() === '' || $this->token() === '') {
            return $this->summary(
                false,
                0,
                0,
                0,
                null,
                'Payroll integration is not configured. Set PAYROLL_API_BASE_URL and PAYROLL_HR3_TOKEN in .env.'
            );
        }

        $cycleIds = null;
        if ($lastPeriods !== null && $lastPeriods > 0) {
            $cycleIds = DB::table('review_cycles as rc')
                ->whereExists(function ($q) {
                    $q->selectRaw('1')
                        ->from('performance_reviews as pr')
                        ->whereColumn('pr.cycle_id', 'rc.cycle_id')
                        ->where('pr.status', ReviewStatus::FINISHED)
                        ->whereNotNull('pr.overall_score');
                })
                ->orderByDesc('rc.end_date')
                ->orderByDesc('rc.start_date')
                ->limit($lastPeriods)
                ->pluck('rc.cycle_id')
                ->all();
        }

        $finalQuery = $this->baseReviewQuery()
            ->where('pr.status', ReviewStatus::FINISHED)
            ->whereNotNull('pr.overall_score');

        if ($cycleIds !== null) {
            if (empty($cycleIds)) {
                $finalRows = collect();
            } else {
                $finalRows = $finalQuery->whereIn('pr.cycle_id', $cycleIds);
                if (! $forceResend) {
                    $finalRows->where(function ($q) {
                        $q->whereIn('pr.payroll_sync_status', [self::SYNC_NOT_SENT, self::SYNC_FAILED])
                            ->orWhereNull('pr.payroll_sync_status')
                            ->orWhere('pr.payroll_last_payload_status', 'cancelled');
                    });
                }
                $finalRows = $finalRows->orderBy('rc.start_date')->orderBy('e.employee_code')->get();
            }
        } else {
            if (! $forceResend) {
                $finalQuery->where(function ($q) {
                    $q->whereIn('pr.payroll_sync_status', [self::SYNC_NOT_SENT, self::SYNC_FAILED])
                        ->orWhereNull('pr.payroll_sync_status')
                        ->orWhere('pr.payroll_last_payload_status', 'cancelled');
                });
            }
            $finalRows = $finalQuery->orderBy('rc.start_date')->orderBy('e.employee_code')->get();
        }

        // Retry any withdrawn reviews whose cancellation failed to reach Payroll earlier.
        $cancelQuery = $this->baseReviewQuery()
            ->where('pr.status', '!=', ReviewStatus::FINISHED)
            ->where('pr.payroll_last_payload_status', 'final')
            ->whereIn('pr.payroll_sync_status', [self::SYNC_SENT, self::SYNC_FAILED]);

        if ($cycleIds !== null && ! empty($cycleIds)) {
            $cancelQuery->whereIn('pr.cycle_id', $cycleIds);
        }
        $cancelRows = ($cycleIds !== null && empty($cycleIds)) ? collect() : $cancelQuery->get();

        if ($finalRows->isEmpty() && $cancelRows->isEmpty()) {
            $hasAnyFinal = DB::table('performance_reviews as pr')
                ->where('pr.status', ReviewStatus::FINISHED)
                ->whereNotNull('pr.overall_score')
                ->when($cycleIds !== null, function ($q) use ($cycleIds) {
                    if (empty($cycleIds)) {
                        $q->whereRaw('1 = 0');
                    } else {
                        $q->whereIn('pr.cycle_id', $cycleIds);
                    }
                })
                ->exists();

            $msg = $hasAnyFinal
                ? 'All final performance ratings are already synced to Payroll.'
                : 'No final ratings found to send.';

            return $this->summary(true, 0, 0, 0, null, $msg);
        }

        $sent = 0;
        $failed = 0;
        $skipped = 0;
        $lastCode = null;
        $messages = [];
        $allSucceeded = true;

        if ($finalRows->isNotEmpty()) {
            $res = $this->dispatchRows($finalRows->all(), 'final');
            $sent += $res['sent'];
            $failed += $res['failed'];
            $skipped += $res['skipped'];
            $lastCode = $res['status_code'] ?? $lastCode;
            $messages[] = $res['message'];
            $allSucceeded = $allSucceeded && $res['success'];
        }

        if ($cancelRows->isNotEmpty() && $allSucceeded) {
            $res = $this->dispatchRows($cancelRows->all(), 'cancelled');
            $sent += $res['sent'];
            $failed += $res['failed'];
            $skipped += $res['skipped'];
            $lastCode = $res['status_code'] ?? $lastCode;
            $messages[] = $res['message'];
            $allSucceeded = $allSucceeded && $res['success'];
        }

        return $this->summary($allSucceeded, $sent, $failed, $skipped, $lastCode, implode(' ', array_filter($messages)));
    }

    /**
     * Map a 1.00–5.00 SPMS numerical rating to Payroll's adjectival rating scale.
     */
    public static function adjectivalRating(float $score): string
    {
        if ($score >= 4.50) {
            return 'Outstanding';
        }
        if ($score >= 3.50) {
            return 'Very Satisfactory';
        }
        if ($score >= 2.50) {
            return 'Satisfactory';
        }
        if ($score >= 1.50) {
            return 'Unsatisfactory';
        }

        return 'Poor';
    }

    /**
     * Derive a stable <=30-char ratingPeriod label (e.g. 2026-1, 2026-2, 2026-Annual).
     */
    public static function ratingPeriod(object $cycle): string
    {
        $cycleName = trim((string) ($cycle->cycle_name ?? ''));
        if ($cycleName !== '' && preg_match('/^\d{4}(?:-[12]|-Q[1-4]|-Annual)$/i', $cycleName)) {
            return Str::limit($cycleName, 30, '');
        }

        $startRaw = $cycle->cycle_start_date ?? $cycle->start_date ?? null;
        if ($startRaw) {
            $start = Carbon::parse($startRaw);
            $type = strtolower((string) ($cycle->cycle_type ?? ''));

            if ($type === 'semi_annual') {
                return "{$start->year}-".($start->month <= 6 ? '1' : '2');
            }
            if ($type === 'quarterly') {
                return "{$start->year}-Q{$start->quarter}";
            }
            if ($type === 'annual') {
                return "{$start->year}-Annual";
            }
        }

        $normalized = preg_replace('/\s+/', ' ', $cycleName) ?: Carbon::now()->format('Y');

        return Str::limit($normalized, 30, '');
    }

    /**
     * Build one payload row matching Payroll's API schema.
     *
     * @return array<string, mixed>
     */
    public function buildPayloadRow(object $row, string $targetStatus = 'final'): array
    {
        $ratingPeriod = self::ratingPeriod($row);
        $employeeId = trim((string) ($row->employee_code ?? ''));

        if ($targetStatus === 'cancelled') {
            return [
                'employeeId' => $employeeId,
                'ratingPeriod' => $ratingPeriod,
                'status' => 'cancelled',
            ];
        }

        $score = round((float) $row->overall_score, 2);
        $approvedAt = Carbon::parse($row->signed_at ?? $row->updated_at ?? now())->toDateString();

        return [
            'employeeId' => $employeeId,
            'ratingPeriod' => $ratingPeriod,
            'periodStart' => Carbon::parse($row->cycle_start_date)->toDateString(),
            'periodEnd' => Carbon::parse($row->cycle_end_date)->toDateString(),
            'numericalRating' => $score,
            'adjectivalRating' => self::adjectivalRating($score),
            'status' => 'final',
            'approvedAt' => $approvedAt,
            'reference' => $this->reference($row, $ratingPeriod),
        ];
    }

    /**
     * Dispatch rows in chunks of up to 2,000, tracking per-row delivery status.
     *
     * @param  array<int, object>  $rows
     * @return array{success: bool, sent: int, failed: int, skipped: int, status_code: int|null, message: string}
     */
    private function dispatchRows(array $rows, string $targetStatus): array
    {
        $baseUrl = $this->baseUrl();
        $token = $this->token();

        if ($baseUrl === '' || $token === '') {
            $msg = 'Payroll integration is not configured (missing PAYROLL_API_BASE_URL or PAYROLL_HR3_TOKEN).';
            $this->markFailed(array_column($rows, 'review_id'), $msg);

            return $this->summary(false, 0, count($rows), 0, null, $msg);
        }

        if (! HrIntegrationService::isSafeUrl($baseUrl)) {
            $msg = 'Blocked Payroll push: PAYROLL_API_BASE_URL must be a public HTTPS URL.';
            $this->markFailed(array_column($rows, 'review_id'), $msg);

            return $this->summary(false, 0, count($rows), 0, null, $msg);
        }

        $sendable = [];
        $preFailed = 0;

        foreach ($rows as $row) {
            if (trim((string) ($row->employee_code ?? '')) === '') {
                $this->markFailed([$row->review_id], 'Employee is missing employee_code required by Payroll.');
                $preFailed++;

                continue;
            }
            $sendable[] = $row;
        }

        if (empty($sendable)) {
            return $this->summary(false, 0, $preFailed, 0, null, 'No eligible rows had a valid employee_code.');
        }

        $endpoint = rtrim($baseUrl, '/').self::ENDPOINT_PATH;
        $timeout = $this->timeoutSeconds();

        $totalSent = 0;
        $totalFailed = $preFailed;
        $totalSkipped = 0;
        $lastCode = null;
        $lastMessage = '';
        $hadBatchFailure = $preFailed > 0;

        foreach (array_chunk($sendable, self::MAX_BATCH_SIZE) as $chunk) {
            $payload = [];
            $keyMap = [];

            foreach ($chunk as $row) {
                $item = $this->buildPayloadRow($row, $targetStatus);
                $payload[] = $item;
                $key = $this->rowKey($item['employeeId'], $item['ratingPeriod']);
                $keyMap[$key][] = $row->review_id;
            }

            try {
                $response = Http::withToken($token)
                    ->acceptJson()
                    ->asJson()
                    ->timeout($timeout)
                    ->post($endpoint, ['data' => $payload]);
            } catch (\Throwable $e) {
                $msg = 'Payroll connection failed: '.Str::limit($e->getMessage(), 250);
                Log::warning('Payroll rating push failed', ['error' => $e->getMessage(), 'count' => count($chunk)]);
                $this->markFailed(array_column($chunk, 'review_id'), $msg);
                $totalFailed += count($chunk);
                $hadBatchFailure = true;
                $lastMessage = $msg;

                break;
            }

            $lastCode = $response->status();

            if ($lastCode === 200) {
                $result = $this->processSuccessResponse($response, $chunk, $keyMap, $targetStatus);
                $totalSent += $result['sent'];
                $totalFailed += $result['failed'];
                $totalSkipped += $result['skipped'];
                $lastMessage = $result['message'];
                if ($result['failed'] > 0) {
                    $hadBatchFailure = true;
                }

                continue;
            }

            $msg = $this->errorMessageForResponse($response);
            Log::warning('Payroll rating push rejected', [
                'status' => $lastCode,
                'message' => $msg,
                'count' => count($chunk),
            ]);
            $this->markFailed(array_column($chunk, 'review_id'), $msg);
            $totalFailed += count($chunk);
            $hadBatchFailure = true;
            $lastMessage = $msg;

            // Never retry 401/422/429/503/5xx in a tight loop.
            break;
        }

        $this->recordAudit($targetStatus, $totalSent, $totalFailed, $totalSkipped, $lastCode);

        $summaryMsg = $lastMessage !== ''
            ? $lastMessage
            : "Synced {$totalSent} rating(s) to Payroll"
                .($totalFailed > 0 ? " ({$totalFailed} failed/skipped)" : '.');

        $this->updateIntegrationSyncStatus(! $hadBatchFailure, $summaryMsg, $totalSent);

        return $this->summary(! $hadBatchFailure, $totalSent, $totalFailed, $totalSkipped, $lastCode, $summaryMsg);
    }

    /**
     * Process an HTTP 200 batch response, mapping skipped `issues` back to specific rows.
     *
     * @param  array<int, object>  $chunk
     * @param  array<string, array<int, string>>  $keyMap
     * @return array{sent: int, failed: int, skipped: int, message: string}
     */
    private function processSuccessResponse(Response $response, array $chunk, array $keyMap, string $targetStatus): array
    {
        $body = $response->json();
        if (! is_array($body)) {
            $msg = 'Payroll returned invalid JSON in HTTP 200 response.';
            $this->markFailed(array_column($chunk, 'review_id'), $msg);

            return ['sent' => 0, 'failed' => count($chunk), 'skipped' => 0, 'message' => $msg];
        }

        $accepted = (int) ($body['created'] ?? 0)
            + (int) ($body['updated'] ?? 0)
            + (int) ($body['unchanged'] ?? 0)
            + (int) ($body['cancelled'] ?? 0);
        $skipped = (int) ($body['skipped'] ?? 0);
        $issues = is_array($body['issues'] ?? null) ? $body['issues'] : [];

        $failedReasons = [];
        $informationalNotes = [];

        foreach ($issues as $issue) {
            if (! is_string($issue) || trim($issue) === '') {
                continue;
            }

            // Informational notice: Payroll stored the rating and will link it once HR1 sends the employee.
            if (str_contains(strtolower($issue), 'is not in payroll employee records yet')) {
                $informationalNotes[] = $issue;

                continue;
            }

            $matchedIds = $this->matchIssueToReviewIds($issue, $keyMap);
            foreach ($matchedIds as $rid) {
                $failedReasons[$rid] = $issue;
            }
        }

        if (! empty($informationalNotes)) {
            Log::info('Payroll rating sync informational notices', ['issues' => $informationalNotes]);
        }

        $sentIds = [];
        $now = now();

        if ($skipped > 0) {
            foreach ($failedReasons as $rid => $reason) {
                $this->markFailed([$rid], $reason, $now);
            }

            $remainingIds = array_values(array_diff(array_column($chunk, 'review_id'), array_keys($failedReasons)));

            if ($accepted === 0) {
                $fallbackReason = ! empty($issues)
                    ? implode(' | ', array_slice($issues, 0, 3))
                    : "Payroll skipped all {$skipped} row(s).";
                $this->markFailed($remainingIds, $fallbackReason, $now);
                $failedCount = count($chunk);

                return [
                    'sent' => 0,
                    'failed' => $failedCount,
                    'skipped' => $skipped,
                    'message' => "Payroll skipped {$skipped} rating(s): {$fallbackReason}",
                ];
            }

            if (count($failedReasons) < $skipped && ! empty($remainingIds)) {
                $unconfirmedReason = "Payroll skipped {$skipped} row(s) in batch and did not identify all skipped rows.";
                $this->markFailed($remainingIds, $unconfirmedReason, $now);

                return [
                    'sent' => 0,
                    'failed' => count($chunk),
                    'skipped' => $skipped,
                    'message' => $unconfirmedReason,
                ];
            }

            $sentIds = $remainingIds;
        } else {
            $sentIds = array_column($chunk, 'review_id');
        }

        if (! empty($sentIds)) {
            $this->markSent($sentIds, $targetStatus, $now);
        }

        $failedCount = count($failedReasons);
        $sentCount = count($sentIds);

        $msg = "Payroll processed batch: {$sentCount} accepted";
        if ($skipped > 0) {
            $msg .= ", {$skipped} skipped";
        }
        $msg .= '.';

        return [
            'sent' => $sentCount,
            'failed' => $failedCount,
            'skipped' => $skipped,
            'message' => $msg,
        ];
    }

    /**
     * Match a Payroll `issues` entry back to review_id(s) via employeeId + ratingPeriod.
     *
     * @param  array<string, array<int, string>>  $keyMap
     * @return array<int, string>
     */
    private function matchIssueToReviewIds(string $issue, array $keyMap): array
    {
        if (preg_match('/^\s*([^\s:]+)\s+([^:]+):/', $issue, $m)) {
            $key = $this->rowKey($m[1], $m[2]);
            if (isset($keyMap[$key])) {
                return $keyMap[$key];
            }
        }

        $matched = [];
        foreach ($keyMap as $key => $ids) {
            [$empId, $period] = explode('|', $key, 2);
            if ($empId !== '' && $period !== '' && str_contains($issue, $empId) && str_contains($issue, $period)) {
                $matched = array_merge($matched, $ids);
            }
        }

        return array_values(array_unique($matched));
    }

    private function errorMessageForResponse(Response $response): string
    {
        $status = $response->status();
        $bodyMsg = $response->json('message');
        $detail = is_string($bodyMsg) && trim($bodyMsg) !== ''
            ? trim($bodyMsg)
            : Str::limit(trim($response->body()), 200);

        return match ($status) {
            401 => 'Authentication failed (HTTP 401): check PAYROLL_HR3_TOKEN.',
            422 => 'Validation error (HTTP 422): '.($detail !== '' ? $detail : 'invalid payload format.'),
            429 => 'Rate limit exceeded (HTTP 429): wait one minute and retry.',
            503 => 'Payroll token not configured on Payroll server (HTTP 503).',
            default => "Payroll error (HTTP {$status})".($detail !== '' ? ": {$detail}" : '.'),
        };
    }

    private function baseReviewQuery()
    {
        return DB::table('performance_reviews as pr')
            ->join('employees as e', 'pr.employee_id', '=', 'e.employee_id')
            ->join('review_cycles as rc', 'pr.cycle_id', '=', 'rc.cycle_id')
            ->select(
                'pr.review_id',
                'pr.employee_id',
                'pr.cycle_id',
                'pr.status',
                'pr.overall_score',
                'pr.signed_at',
                'pr.updated_at',
                'pr.payroll_sync_status',
                'pr.payroll_last_payload_status',
                'e.employee_code',
                'rc.cycle_name',
                'rc.cycle_type',
                'rc.start_date as cycle_start_date',
                'rc.end_date as cycle_end_date'
            );
    }

    /**
     * @param  array<int, string>  $reviewIds
     */
    private function markSent(array $reviewIds, string $payloadStatus, ?Carbon $timestamp = null): void
    {
        if (empty($reviewIds)) {
            return;
        }
        $now = $timestamp ?? now();

        DB::table('performance_reviews')
            ->whereIn('review_id', $reviewIds)
            ->update([
                'payroll_sync_status' => self::SYNC_SENT,
                'payroll_last_payload_status' => $payloadStatus,
                'payroll_synced_at' => $now,
                'payroll_last_attempt_at' => $now,
                'payroll_sync_error' => null,
            ]);
    }

    /**
     * @param  array<int, string>  $reviewIds
     */
    private function markFailed(array $reviewIds, string $message, ?Carbon $timestamp = null): void
    {
        if (empty($reviewIds)) {
            return;
        }
        $now = $timestamp ?? now();

        DB::table('performance_reviews')
            ->whereIn('review_id', $reviewIds)
            ->update([
                'payroll_sync_status' => self::SYNC_FAILED,
                'payroll_last_attempt_at' => $now,
                'payroll_sync_error' => Str::limit($message, 1000),
            ]);
    }

    private function recordAudit(string $payloadStatus, int $sent, int $failed, int $skipped, ?int $statusCode): void
    {
        try {
            if (Schema::hasTable('audit_trails')) {
                AuditTrail::record(
                    'payroll_ratings_synced',
                    'performance_reviews',
                    'payroll_batch',
                    afterState: [
                        'payload_status' => $payloadStatus,
                        'sent' => $sent,
                        'failed' => $failed,
                        'skipped' => $skipped,
                        'http_status' => $statusCode,
                    ]
                );
            }
        } catch (\Throwable) {
        }
    }

    private function reference(object $row, string $ratingPeriod): string
    {
        $shortId = strtoupper(substr(str_replace('-', '', (string) $row->review_id), 0, 8));

        return Str::limit("IPCR-{$ratingPeriod}-{$shortId}", 180, '');
    }

    private function rowKey(string $employeeId, string $ratingPeriod): string
    {
        return trim($employeeId).'|'.trim($ratingPeriod);
    }

    private function integrationRow(): ?object
    {
        if (! Schema::hasTable('system_integrations')) {
            return null;
        }

        return DB::table('system_integrations')->where('system_code', 'payroll')->first();
    }

    private function baseUrl(): string
    {
        $row = $this->integrationRow();
        if ($row && ! empty($row->base_url)) {
            return trim((string) $row->base_url);
        }

        return trim((string) config('services.payroll.base_url', ''));
    }

    private function token(): string
    {
        $row = $this->integrationRow();
        if ($row && ! empty($row->api_key)) {
            try {
                return trim(Crypt::decryptString((string) $row->api_key));
            } catch (\Throwable) {
                return trim((string) $row->api_key);
            }
        }

        return trim((string) config('services.payroll.token', ''));
    }

    private function timeoutSeconds(): int
    {
        $row = $this->integrationRow();
        if ($row && ! empty($row->timeout)) {
            return max(5, (int) $row->timeout);
        }

        return max(5, (int) config('services.payroll.timeout', 30));
    }

    private function updateIntegrationSyncStatus(bool $success, string $message, int $sentCount): void
    {
        if (! Schema::hasTable('system_integrations')) {
            return;
        }

        $row = DB::table('system_integrations')->where('system_code', 'payroll')->first();
        if (! $row) {
            return;
        }

        DB::table('system_integrations')->where('system_code', 'payroll')->update([
            'last_synced_at' => now(),
            'last_sync_status' => $success ? 'success' : 'error',
            'last_sync_message' => Str::limit($message, 500),
            'synced_records_count' => $success ? ((int) $row->synced_records_count + $sentCount) : (int) $row->synced_records_count,
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array{success: bool, sent: int, failed: int, skipped: int, status_code: int|null, message: string}
     */
    private function summary(bool $success, int $sent, int $failed, int $skipped, ?int $statusCode, string $message): array
    {
        return [
            'success' => $success,
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
            'status_code' => $statusCode,
            'message' => $message,
        ];
    }
}
