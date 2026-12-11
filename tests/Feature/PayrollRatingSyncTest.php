<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PayrollRatingSyncService;
use App\Support\ReviewStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PayrollRatingSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $deptId;

    private string $roleId;

    private string $kpiId;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.payroll.base_url', 'https://payroll.djnrmhs.com');
        Config::set('services.payroll.token', 'test-payroll-token');
        Config::set('services.payroll.timeout', 15);

        $this->deptId = (string) Str::uuid();
        DB::table('departments')->insert([
            'department_id' => $this->deptId,
            'name' => 'Nursing Services',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $this->roleId,
            'role_name' => 'Staff Nurse',
            'role_slug' => 'staff-nurse',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->kpiId = (string) Str::uuid();
        DB::table('kpi_library')->insert([
            'kpi_id' => $this->kpiId,
            'kpi_name' => 'Clinical Care Quality',
            'kpi_category' => 'clinical',
            'weight' => 1.00,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createEmployee(string $code, ?string $supervisorId = null): string
    {
        $id = (string) Str::uuid();
        DB::table('employees')->insert([
            'employee_id' => $id,
            'first_name' => 'Test',
            'last_name' => $code,
            'email' => strtolower($code).'@hospital.test',
            'employee_code' => $code,
            'department_id' => $this->deptId,
            'role_id' => $this->roleId,
            'supervisor_id' => $supervisorId,
            'employment_status' => 'active',
            'hire_date' => '2024-01-10',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function createUser(string $role, string $employeeId): User
    {
        $emp = DB::table('employees')->where('employee_id', $employeeId)->first();

        return User::create([
            'name' => $emp->first_name.' '.$emp->last_name,
            'email' => $emp->email,
            'password' => bcrypt('password'),
            'role' => $role,
            'employee_id' => $employeeId,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function createCycle(string $creatorId, array $overrides = []): string
    {
        $cycleId = (string) Str::uuid();
        DB::table('review_cycles')->insert(array_merge([
            'cycle_id' => $cycleId,
            'cycle_name' => '2026 First Semester IPCR',
            'cycle_type' => 'semi_annual',
            'start_date' => '2026-01-01',
            'end_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
            'created_by' => $creatorId,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return $cycleId;
    }

    private function createReview(string $employeeId, string $cycleId, string $reviewerId, array $overrides = []): array
    {
        $reviewId = (string) Str::uuid();
        DB::table('performance_reviews')->insert(array_merge([
            'review_id' => $reviewId,
            'employee_id' => $employeeId,
            'cycle_id' => $cycleId,
            'reviewer_id' => $reviewerId,
            'review_type' => 'standard',
            'status' => ReviewStatus::DRAFT,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        $scoreId = (string) Str::uuid();
        DB::table('review_kpi_scores')->insert([
            'score_id' => $scoreId,
            'review_id' => $reviewId,
            'kpi_id' => $this->kpiId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$reviewId, $scoreId];
    }

    public function test_finalizing_a_rating_automatically_pushes_to_payroll_and_marks_sent(): void
    {
        Http::fake([
            'https://payroll.djnrmhs.com/api/integration/hr3/performance-ratings' => Http::response([
                'status' => 'ok',
                'total_received' => 1,
                'created' => 1,
                'updated' => 0,
                'unchanged' => 0,
                'cancelled' => 0,
                'skipped' => 0,
                'issues' => [],
            ], 200),
        ]);

        $supervisorEmp = $this->createEmployee('EMP-001');
        $supervisorUser = $this->createUser('supervisor', $supervisorEmp);
        $staffEmp = $this->createEmployee('EMP-003', $supervisorEmp);

        $cycleId = $this->createCycle($supervisorEmp, [
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ]);
        [$reviewId, $scoreId] = $this->createReview($staffEmp, $cycleId, $supervisorEmp);

        $this->actingAs($supervisorUser)
            ->put(route('performance.reviews.score.save', $reviewId), [
                'scores' => [
                    $scoreId => ['supervisor_score' => 4.25, 'comments' => 'Strong clinical execution'],
                ],
                'status' => ReviewStatus::FINISHED,
            ])
            ->assertRedirect(route('performance.show', $reviewId))
            ->assertSessionHas('success');

        Http::assertSent(function (ClientRequest $request) {
            $row = $request['data'][0] ?? null;

            return $request->url() === 'https://payroll.djnrmhs.com/api/integration/hr3/performance-ratings'
                && $request->hasHeader('Authorization', 'Bearer test-payroll-token')
                && is_array($row)
                && $row['employeeId'] === 'EMP-003'
                && $row['ratingPeriod'] === '2026-1'
                && $row['periodStart'] === '2026-01-01'
                && $row['periodEnd'] === '2026-12-31'
                && (float) $row['numericalRating'] === 4.25
                && $row['adjectivalRating'] === 'Very Satisfactory'
                && $row['status'] === 'final'
                && ! empty($row['approvedAt'])
                && str_starts_with($row['reference'], 'IPCR-2026-1-');
        });

        $review = DB::table('performance_reviews')->where('review_id', $reviewId)->first();
        $this->assertSame('sent', $review->payroll_sync_status);
        $this->assertSame('final', $review->payroll_last_payload_status);
        $this->assertNull($review->payroll_sync_error);
        $this->assertNotNull($review->payroll_synced_at);
    }

    public function test_draft_rating_is_not_sent_to_payroll(): void
    {
        Http::fake();

        $supervisorEmp = $this->createEmployee('EMP-001');
        $supervisorUser = $this->createUser('supervisor', $supervisorEmp);
        $staffEmp = $this->createEmployee('EMP-004', $supervisorEmp);

        $cycleId = $this->createCycle($supervisorEmp);
        [$reviewId, $scoreId] = $this->createReview($staffEmp, $cycleId, $supervisorEmp);

        $this->actingAs($supervisorUser)
            ->put(route('performance.reviews.score.save', $reviewId), [
                'scores' => [
                    $scoreId => ['supervisor_score' => 4.00, 'comments' => 'Draft only'],
                ],
                'status' => ReviewStatus::DRAFT,
            ])
            ->assertRedirect(route('performance.show', $reviewId));

        Http::assertNothingSent();

        $review = DB::table('performance_reviews')->where('review_id', $reviewId)->first();
        $this->assertSame('not_sent', $review->payroll_sync_status);
    }

    public function test_updating_final_rating_resends_and_reopening_to_draft_sends_cancellation(): void
    {
        Http::fake([
            'https://payroll.djnrmhs.com/api/integration/hr3/performance-ratings' => Http::sequence()
                ->push(['status' => 'ok', 'total_received' => 1, 'created' => 1, 'updated' => 0, 'unchanged' => 0, 'cancelled' => 0, 'skipped' => 0, 'issues' => []], 200)
                ->push(['status' => 'ok', 'total_received' => 1, 'created' => 0, 'updated' => 1, 'unchanged' => 0, 'cancelled' => 0, 'skipped' => 0, 'issues' => []], 200)
                ->push(['status' => 'ok', 'total_received' => 1, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'cancelled' => 1, 'skipped' => 0, 'issues' => []], 200),
        ]);

        $supervisorEmp = $this->createEmployee('EMP-001');
        $supervisorUser = $this->createUser('supervisor', $supervisorEmp);
        $staffEmp = $this->createEmployee('EMP-005', $supervisorEmp);

        $cycleId = $this->createCycle($supervisorEmp);
        [$reviewId, $scoreId] = $this->createReview($staffEmp, $cycleId, $supervisorEmp);

        // 1. Initial finish -> 4.00
        $this->actingAs($supervisorUser)->put(route('performance.reviews.score.save', $reviewId), [
            'scores' => [$scoreId => ['supervisor_score' => 4.00]],
            'status' => ReviewStatus::FINISHED,
        ])->assertRedirect();

        // 2. Correction while still final -> 4.65 (Outstanding)
        $this->actingAs($supervisorUser)->put(route('performance.reviews.score.save', $reviewId), [
            'scores' => [$scoreId => ['supervisor_score' => 4.65]],
            'status' => ReviewStatus::FINISHED,
        ])->assertRedirect();

        // 3. Reopen to draft -> sends cancelled
        $this->actingAs($supervisorUser)->put(route('performance.reviews.score.save', $reviewId), [
            'scores' => [$scoreId => ['supervisor_score' => 4.65]],
            'status' => ReviewStatus::DRAFT,
        ])->assertRedirect();

        $recorded = Http::recorded();
        $this->assertCount(3, $recorded);
        $this->assertSame('final', $recorded[0][0]['data'][0]['status']);
        $this->assertSame(4.0, (float) $recorded[0][0]['data'][0]['numericalRating']);

        $this->assertSame('final', $recorded[1][0]['data'][0]['status']);
        $this->assertSame('Outstanding', $recorded[1][0]['data'][0]['adjectivalRating']);

        $this->assertSame('cancelled', $recorded[2][0]['data'][0]['status']);
        $this->assertSame('EMP-005', $recorded[2][0]['data'][0]['employeeId']);
        $this->assertSame('2026-1', $recorded[2][0]['data'][0]['ratingPeriod']);

        $review = DB::table('performance_reviews')->where('review_id', $reviewId)->first();
        $this->assertSame('sent', $review->payroll_sync_status);
        $this->assertSame('cancelled', $review->payroll_last_payload_status);
    }

    public function test_skipped_row_stays_not_sent_with_issue_while_informational_and_accepted_rows_mark_sent(): void
    {
        Http::fake([
            'https://payroll.djnrmhs.com/api/integration/hr3/performance-ratings' => Http::response([
                'status' => 'ok',
                'total_received' => 3,
                'created' => 1,
                'updated' => 0,
                'unchanged' => 1,
                'cancelled' => 0,
                'skipped' => 1,
                'issues' => [
                    'EMP-011 2026-1 is not in Payroll Employee Records yet.',
                    'EMP-010 2026-1: status "for_review" is not final. Send only final (approved) ratings, or "cancelled" to withdraw one.',
                ],
            ], 200),
        ]);

        $adminEmp = $this->createEmployee('EMP-001');
        $empA = $this->createEmployee('EMP-010', $adminEmp);
        $empB = $this->createEmployee('EMP-011', $adminEmp);
        $empC = $this->createEmployee('EMP-012', $adminEmp);

        $cycleId = $this->createCycle($adminEmp);
        [$revSkipped] = $this->createReview($empA, $cycleId, $adminEmp, [
            'status' => ReviewStatus::FINISHED,
            'overall_score' => 4.10,
            'signed_at' => now(),
        ]);
        [$revInfo] = $this->createReview($empB, $cycleId, $adminEmp, [
            'status' => ReviewStatus::FINISHED,
            'overall_score' => 3.80,
            'signed_at' => now(),
        ]);
        [$revOk] = $this->createReview($empC, $cycleId, $adminEmp, [
            'status' => ReviewStatus::FINISHED,
            'overall_score' => 4.70,
            'signed_at' => now(),
        ]);

        $result = app(PayrollRatingSyncService::class)->syncPendingBatch();

        $this->assertFalse($result['success']);
        $this->assertSame(2, $result['sent']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(1, $result['skipped']);

        $skippedRow = DB::table('performance_reviews')->where('review_id', $revSkipped)->first();
        $this->assertSame('failed', $skippedRow->payroll_sync_status);
        $this->assertStringContainsString('status "for_review" is not final', (string) $skippedRow->payroll_sync_error);
        $this->assertNull($skippedRow->payroll_synced_at);

        $infoRow = DB::table('performance_reviews')->where('review_id', $revInfo)->first();
        $this->assertSame('sent', $infoRow->payroll_sync_status);

        $okRow = DB::table('performance_reviews')->where('review_id', $revOk)->first();
        $this->assertSame('sent', $okRow->payroll_sync_status);
    }

    public function test_http_401_and_422_do_not_mark_sent_and_do_not_retry_in_a_loop(): void
    {
        $adminEmp = $this->createEmployee('EMP-001');
        $staffEmp = $this->createEmployee('EMP-020', $adminEmp);
        $cycleId = $this->createCycle($adminEmp);
        [$reviewId] = $this->createReview($staffEmp, $cycleId, $adminEmp, [
            'status' => ReviewStatus::FINISHED,
            'overall_score' => 3.60,
            'signed_at' => now(),
        ]);

        Http::fake([
            'https://payroll.djnrmhs.com/api/integration/hr3/performance-ratings' => Http::response([
                'message' => 'Unauthorized',
            ], 401),
        ]);

        $result401 = app(PayrollRatingSyncService::class)->syncReview($reviewId);

        $this->assertFalse($result401['success']);
        $this->assertSame(401, $result401['status_code']);
        Http::assertSentCount(1);

        $row = DB::table('performance_reviews')->where('review_id', $reviewId)->first();
        $this->assertSame('failed', $row->payroll_sync_status);
        $this->assertStringContainsString('401', (string) $row->payroll_sync_error);
        $this->assertNull($row->payroll_synced_at);
    }

    public function test_artisan_command_and_admin_button_sync_pending_ratings(): void
    {
        Http::fake([
            'https://payroll.djnrmhs.com/api/integration/hr3/performance-ratings' => Http::response([
                'status' => 'ok',
                'total_received' => 1,
                'created' => 1,
                'updated' => 0,
                'unchanged' => 0,
                'cancelled' => 0,
                'skipped' => 0,
                'issues' => [],
            ], 200),
        ]);

        $adminEmp = $this->createEmployee('EMP-001');
        $adminUser = $this->createUser('admin', $adminEmp);
        $staffEmp = $this->createEmployee('EMP-030', $adminEmp);
        $staffUser = $this->createUser('staff', $staffEmp);

        $cycleId = $this->createCycle($adminEmp);
        [$reviewId] = $this->createReview($staffEmp, $cycleId, $adminEmp, [
            'status' => ReviewStatus::FINISHED,
            'overall_score' => 3.20,
            'signed_at' => now(),
        ]);

        // Staff cannot trigger manual Payroll sync
        $this->actingAs($staffUser)
            ->post(route('performance.payroll.sync'))
            ->assertStatus(403);

        // Artisan command syncs the unsent rating
        $this->artisan('hims:sync-payroll-ratings')->assertSuccessful();

        $this->assertDatabaseHas('performance_reviews', [
            'review_id' => $reviewId,
            'payroll_sync_status' => 'sent',
            'payroll_last_payload_status' => 'final',
        ]);

        // Admin button works and reports everything already synced
        $this->actingAs($adminUser)
            ->post(route('performance.payroll.sync'))
            ->assertRedirect(route('performance.index'))
            ->assertSessionHas('success', 'All final performance ratings are already synced to Payroll.');
    }

    public function test_sync_pending_reports_no_final_ratings_found_when_only_drafts_exist(): void
    {
        $result = app(PayrollRatingSyncService::class)->syncPendingBatch();

        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['sent']);
        $this->assertSame('No final ratings found to send.', $result['message']);
    }

    public function test_spms_adjectival_scale_and_rating_period_mapping(): void
    {
        $this->assertSame('Outstanding', PayrollRatingSyncService::adjectivalRating(4.50));
        $this->assertSame('Very Satisfactory', PayrollRatingSyncService::adjectivalRating(4.25));
        $this->assertSame('Very Satisfactory', PayrollRatingSyncService::adjectivalRating(3.50));
        $this->assertSame('Satisfactory', PayrollRatingSyncService::adjectivalRating(3.00));
        $this->assertSame('Unsatisfactory', PayrollRatingSyncService::adjectivalRating(2.00));
        $this->assertSame('Poor', PayrollRatingSyncService::adjectivalRating(1.25));

        $this->assertSame('2026-1', PayrollRatingSyncService::ratingPeriod((object) [
            'cycle_name' => 'Midyear Review',
            'cycle_type' => 'semi_annual',
            'start_date' => '2026-01-01',
        ]));
        $this->assertSame('2026-2', PayrollRatingSyncService::ratingPeriod((object) [
            'cycle_name' => 'Year-End Review',
            'cycle_type' => 'semi_annual',
            'start_date' => '2026-07-01',
        ]));
        $this->assertSame('2026-Q3', PayrollRatingSyncService::ratingPeriod((object) [
            'cycle_name' => 'Q3 Review',
            'cycle_type' => 'quarterly',
            'start_date' => '2026-07-01',
        ]));
        $this->assertSame('2026-Annual', PayrollRatingSyncService::ratingPeriod((object) [
            'cycle_name' => '2026 Annual Performance Review',
            'cycle_type' => 'annual',
            'start_date' => '2026-01-01',
        ]));
    }
}
