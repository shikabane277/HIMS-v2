<?php

namespace App\Http\Controllers;

use App\Services\PayrollRatingSyncService;
use App\Services\PerformanceService;
use App\Support\AuditTrail;
use App\Support\CycleStatus;
use App\Support\KpiWeighting;
use App\Support\ReviewStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PerformanceController extends Controller
{
    public function __construct(
        private ?PerformanceService $performanceService = null,
        private ?PayrollRatingSyncService $payrollSync = null,
    ) {
        $this->performanceService ??= app(PerformanceService::class);
        $this->payrollSync ??= app(PayrollRatingSyncService::class);
    }

    /* ── REVIEW AUTHORITY ──────────────────────────────────────────────
     |
     | Who may read, open and score a review is decided by identity — the
     | reporting line in `employees.supervisor_id` — not by `users.role`.
     | A role opens the door to the screens; it never decides whose review
     | you may touch.
     |
     | A review is one reviewer's assessment of one employee. There is no
     | self-assessment and no peer input: the only person who writes scores is
     | the account named in `reviewer_id`, which is always the account that
     | created the review. That account must be linked to an employee record —
     | an unlinked login cannot review anyone, because there would be nobody to
     | hold responsible for what it wrote.
     */

    private function scopeToVisibleReviews($query)
    {
        return $this->performanceService->scopeToVisibleReviews($query, $this->currentEmployeeId());
    }

    private function canViewReview(object $review): bool
    {
        return $this->performanceService->canViewReview($review, $this->currentEmployeeId());
    }

    private function canScoreReview(object $review): bool
    {
        if (auth()->user()?->isPlatformAdminOnly()) {
            return false;
        }

        return $this->performanceService->canScoreReview($review, $this->currentEmployeeId());
    }

    private function reviewIsFrozen(object $review): bool
    {
        return $this->performanceService->reviewIsFrozen($review);
    }

    private function markScoreable($reviews)
    {
        return $this->performanceService->markScoreable($reviews, $this->currentEmployeeId());
    }

    private function markCycleStatus($cycles)
    {
        return $this->performanceService->markCycleStatus($cycles);
    }

    /* ── INDEX ── */
    public function index()
    {
        $stats = [
            // Cycles that are open today — the stored column says 'active' until
            // somebody edits it, which for a cycle that ended in March is never.
            'active' => CycleStatus::whereNotEnded(
                DB::table('review_cycles')->where('status', CycleStatus::ACTIVE)
            )->count(),
            // Drafts somebody can still act on. A draft whose cycle has closed is
            // frozen half-written and will never be finished, so counting it here
            // would be a permanent nag about work nobody is allowed to do.
            'pending' => DB::table('performance_reviews as pr')
                ->join('review_cycles as rc', 'pr.cycle_id', '=', 'rc.cycle_id')
                ->where('pr.status', ReviewStatus::DRAFT)
                ->where(function ($q) {
                    $q->whereNull('rc.end_date')->orWhere('rc.end_date', '>=', ReviewStatus::today());
                })
                ->count(),
            'pips' => DB::table('performance_improvement_plans')->where('status', 'active')->count(),
        ];

        $statusFilter = request('status');
        $rawCycles = DB::table('review_cycles as rc')
            ->leftJoin('performance_reviews as pr', 'rc.cycle_id', '=', 'pr.cycle_id')
            ->select('rc.*', DB::raw('COUNT(pr.review_id) as reviews_count'), DB::raw('ROUND(AVG(pr.overall_score), 2) as avg_score'))
            ->groupBy('rc.cycle_id')
            ->orderByDesc('rc.start_date')->get();

        $cycles = $this->markCycleStatus($rawCycles);

        if ($statusFilter) {
            $cycles = $cycles->filter(function ($c) use ($statusFilter) {
                return strtolower((string) $c->effective_status) === strtolower($statusFilter);
            });
        }

        $reviews = DB::table('performance_reviews as pr')
            ->join('employees as e', 'pr.employee_id', '=', 'e.employee_id')
            ->join('review_cycles as rc', 'pr.cycle_id', '=', 'rc.cycle_id')
            ->leftJoin('employees as r', 'pr.reviewer_id', '=', 'r.employee_id')
            ->select('pr.review_id', 'pr.employee_id', 'pr.reviewer_id', 'pr.status', 'pr.overall_score', 'pr.review_type',
                'pr.is_exception_review', 'pr.exception_basis', 'pr.exception_reason',
                'e.first_name as employee_first', 'e.last_name as employee_last', 'e.position_title',
                DB::raw("CONCAT(COALESCE(r.first_name,''),' ',COALESCE(r.last_name,'')) as reviewer_name"),
                'rc.cycle_name', 'rc.end_date as cycle_end_date');

        $reviews = $this->markScoreable(
            $this->scopeToVisibleReviews($reviews)->orderByDesc('pr.updated_at')->limit(20)->get()
        );

        // Chart Metrics: Rating Distribution
        $allScores = DB::table('performance_reviews')
            ->whereNotNull('overall_score')
            ->pluck('overall_score');

        $ratingTiers = [
            'Exceptional (4.50 - 5.00)' => 0,
            'Exceeds (3.75 - 4.49)' => 0,
            'Meets (3.00 - 3.74)' => 0,
            'Needs Dev (< 3.00)' => 0,
        ];
        foreach ($allScores as $scoreVal) {
            $num = (float) $scoreVal;
            if ($num >= 4.50) {
                $ratingTiers['Exceptional (4.50 - 5.00)']++;
            } elseif ($num >= 3.75) {
                $ratingTiers['Exceeds (3.75 - 4.49)']++;
            } elseif ($num >= 3.00) {
                $ratingTiers['Meets (3.00 - 3.74)']++;
            } else {
                $ratingTiers['Needs Dev (< 3.00)']++;
            }
        }

        // Chart Metrics: Cycle Trends (scoped to filtered cycles)
        $trendCycles = $cycles->take(6)->values();
        $cycleTrendLabels = $trendCycles->pluck('cycle_name')->toArray();
        $cycleTrendReviews = $trendCycles->pluck('reviews_count')->map(fn ($v) => (int) $v)->toArray();
        $cycleTrendAvgScores = $trendCycles->pluck('avg_score')->map(fn ($v) => (float) ($v ?? 0))->toArray();

        $payrollStats = [
            'configured' => $this->payrollSync->isConfigured(),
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
            'sent' => DB::table('performance_reviews')
                ->where('payroll_sync_status', PayrollRatingSyncService::SYNC_SENT)
                ->where('payroll_last_payload_status', 'final')
                ->count(),
        ];

        return view('performance.index', compact(
            'stats', 'cycles', 'reviews', 'ratingTiers',
            'cycleTrendLabels', 'cycleTrendReviews', 'cycleTrendAvgScores',
            'payrollStats'
        ));
    }

    /* ── SHOW REVIEW ── */
    public function show($id)
    {
        $review = DB::table('performance_reviews as pr')
            ->join('employees as e', 'pr.employee_id', '=', 'e.employee_id')
            ->join('review_cycles as rc', 'pr.cycle_id', '=', 'rc.cycle_id')
            ->leftJoin('employees as r', 'pr.reviewer_id', '=', 'r.employee_id')
            ->where('pr.review_id', $id)
            ->select('pr.*', 'e.first_name', 'e.last_name', 'e.position_title', 'e.department_id',
                'rc.cycle_name', 'rc.cycle_type', 'rc.end_date as cycle_end_date',
                DB::raw("CONCAT(COALESCE(r.first_name,''),' ',COALESCE(r.last_name,'')) as reviewer_name"))
            ->first();

        abort_if(! $review, 404);

        // The route is open to all authenticated users; what it returns is not.
        // Reading a review means it is yours, you wrote it, or the subject
        // reports to you — a role grants no extra reach here.
        abort_unless($this->canViewReview($review), 403, 'You do not have access to that review.');

        $kpi_scores = DB::table('review_kpi_scores as rks')
            ->join('kpi_library as k', 'rks.kpi_id', '=', 'k.kpi_id')
            ->where('rks.review_id', $id)
            // Named rather than `select *`: the view reads k.weight, and an
            // unqualified join hands it whichever same-named column comes last.
            // `rks.weighted_score` is deliberately absent — the page stopped
            // displaying it, and a selected column nothing reads is the start of
            // the next stale-column bug. It is still written by saveScores() and
            // still read by the gap analysis; it is just not this page's business.
            ->select('rks.score_id', 'rks.supervisor_score',
                'rks.comments', 'k.kpi_name', 'k.kpi_category', 'k.weight')
            ->get();

        // What each KPI's weight is actually worth on this review, and how much of
        // the sheet has been filled in. Both are properties of the set rather than
        // of any one row, so they cannot be derived inside the @foreach.
        // displayShares(), not shares(): the column is read down and added up, so
        // the printed integers have to total 100 rather than each rounding alone.
        $weight_shares = KpiWeighting::displayShares($kpi_scores);
        $rated_count = KpiWeighting::ratedCount($kpi_scores);

        $goals = DB::table('review_goals')->where('review_id', $id)->get();

        $pip = DB::table('performance_improvement_plans')->where('triggered_by_review', $id)->first();

        $effective_status = ReviewStatus::of($review->status, $review->cycle_end_date);

        // Whether to offer the Score button at all. A frozen review has no button
        // even for its own reviewer — the page they would land on is read-only.
        $can_score = $effective_status !== ReviewStatus::COMPLETED && $this->canScoreReview($review);
        $is_subject = $review->employee_id === $this->currentEmployeeId();
        $can_respond = $is_subject
            && $effective_status !== ReviewStatus::DRAFT
            && ! $review->employee_acknowledged_at;

        return view('performance.show', compact('review', 'kpi_scores', 'goals', 'pip',
            'can_score', 'can_respond', 'is_subject', 'effective_status', 'weight_shares', 'rated_count'));
    }

    /** Save the subject's response and optionally acknowledge a completed review. */
    public function storeEmployeeResponse(Request $request, $id)
    {
        $review = DB::table('performance_reviews as pr')
            ->join('review_cycles as rc', 'pr.cycle_id', '=', 'rc.cycle_id')
            ->where('pr.review_id', $id)
            ->select('pr.*', 'rc.end_date as cycle_end_date')
            ->first();

        abort_if(! $review, 404);
        abort_unless(
            $review->employee_id === $this->currentEmployeeId(),
            403,
            'Only the employee named on this review can respond to it.'
        );

        $effectiveStatus = ReviewStatus::of($review->status, $review->cycle_end_date);

        if ($effectiveStatus === ReviewStatus::DRAFT) {
            return back()->with('error', 'You can respond after the reviewer marks the review as finished.');
        }

        if ($review->employee_acknowledged_at) {
            return back()->with('error', 'This review has already been acknowledged and the employee response is locked.');
        }

        $validated = $request->validate([
            'employee_response' => ['nullable', 'string', 'max:4000'],
            'acknowledge' => ['nullable', 'boolean'],
        ]);
        $acknowledge = (bool) ($validated['acknowledge'] ?? false);

        if ($acknowledge && $effectiveStatus !== ReviewStatus::COMPLETED) {
            return back()->withInput()->with('error', 'The review can be acknowledged after the cycle closes.');
        }

        $response = trim((string) ($validated['employee_response'] ?? '')) ?: null;
        $now = now();
        $before = [
            'employee_response' => $review->employee_response,
            'employee_response_submitted_at' => $review->employee_response_submitted_at,
            'employee_acknowledged_at' => $review->employee_acknowledged_at,
        ];
        $after = [
            'employee_response' => $response,
            'employee_response_submitted_at' => $response !== null ? $now : null,
            'employee_acknowledged_at' => $acknowledge ? $now : null,
        ];

        DB::table('performance_reviews')->where('review_id', $id)->update($after + ['updated_at' => $now]);

        AuditTrail::record(
            $acknowledge ? 'review_acknowledged' : 'review_employee_response',
            'performance_reviews',
            $id,
            beforeState: $before,
            afterState: $after,
        );

        return back()->with('success', $acknowledge ? 'Review acknowledged.' : 'Employee response saved.');
    }

    /* ── STORE CYCLE ── */
    public function storeCycle(Request $request)
    {
        $validated = $request->validate([
            'cycle_name' => 'required|string|max:100',
            'cycle_type' => 'required|in:annual,semi_annual,quarterly,probationary',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
        ]);

        $creatorId = $this->currentEmployeeId();
        if (! $creatorId) {
            return back()->withInput()->with('error', 'Your account is not linked to an employee record, so it cannot create a review cycle.');
        }

        $cycleId = (string) Str::uuid();
        $after = [
            'cycle_id' => $cycleId,
            'cycle_name' => $validated['cycle_name'],
            'cycle_type' => $validated['cycle_type'],
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'status' => 'planned',
            'created_by' => $creatorId,
            'created_at' => now(), 'updated_at' => now(),
        ];

        DB::transaction(function () use ($cycleId, $after) {
            DB::table('review_cycles')->insert($after);
            AuditTrail::record('review_cycle_created', 'review_cycles', $cycleId, afterState: $after);
        });

        return redirect()->route('performance.index')->with('success', 'Review cycle created successfully.');
    }

    /* ── SHOW CYCLE ── */
    public function showCycle($id)
    {
        $cycle = DB::table('review_cycles as rc')
            ->leftJoin('employees as c', 'rc.created_by', '=', 'c.employee_id')
            ->where('rc.cycle_id', $id)
            ->select('rc.*', DB::raw("CONCAT(COALESCE(c.first_name,''),' ',COALESCE(c.last_name,'')) as created_by_name"))
            ->first();

        abort_if(! $cycle, 404);

        $cycle->effective_status = CycleStatus::of($cycle->status, $cycle->end_date);

        $reviews = DB::table('performance_reviews as pr')
            ->join('employees as e', 'pr.employee_id', '=', 'e.employee_id')
            ->join('departments as d', 'e.department_id', '=', 'd.department_id')
            ->join('review_cycles as rc', 'pr.cycle_id', '=', 'rc.cycle_id')
            ->leftJoin('employees as r', 'pr.reviewer_id', '=', 'r.employee_id')
            ->where('pr.cycle_id', $id)
            ->select('pr.review_id', 'pr.employee_id', 'pr.reviewer_id', 'pr.status', 'pr.overall_score',
                'pr.supervisor_rating', 'pr.review_type',
                'pr.is_exception_review', 'pr.exception_basis', 'pr.exception_reason',
                DB::raw("CONCAT(e.first_name,' ',e.last_name) as employee_name"),
                'e.position_title', 'd.name as department_name', 'rc.end_date as cycle_end_date',
                DB::raw("CONCAT(COALESCE(r.first_name,''),' ',COALESCE(r.last_name,'')) as reviewer_name"));

        $reviews = $this->markScoreable(
            $this->scopeToVisibleReviews($reviews)->orderBy('e.last_name')->get()
        );

        // Finished vs. draft, not completed vs. in-progress: every review in a
        // cycle shares one end date, so a completed count would read 0 for the
        // whole cycle and then flip to 100% overnight — true, and useless. What a
        // cycle owner actually wants to know is how much of the work is done.
        $stats = [
            'total' => $reviews->count(),
            'finished' => $reviews->where('status', ReviewStatus::FINISHED)->count(),
            'draft' => $reviews->where('status', '!=', ReviewStatus::FINISHED)->count(),
            'avg_score' => round((float) $reviews->whereNotNull('overall_score')->avg('overall_score'), 2),
        ];

        return view('performance.cycles.show', compact('cycle', 'reviews', 'stats'));
    }

    /* ── UPDATE CYCLE ── */
    public function updateCycle(Request $request, $id)
    {
        $before = DB::table('review_cycles')->where('cycle_id', $id)->first();
        abort_if(! $before, 404);

        $validated = $request->validate([
            'cycle_name' => 'required|string|max:100',
            'cycle_type' => 'required|in:annual,semi_annual,quarterly,probationary',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
            'status' => 'required|in:planned,active,closed,archived',
        ]);

        $after = [
            'cycle_name' => $validated['cycle_name'],
            'cycle_type' => $validated['cycle_type'],
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'status' => $validated['status'],
            'updated_at' => now(),
        ];

        DB::transaction(function () use ($id, $before, $after) {
            DB::table('review_cycles')->where('cycle_id', $id)->update($after);
            AuditTrail::record('review_cycle_updated', 'review_cycles', $id,
                beforeState: (array) $before, afterState: $after);
        });

        // Back to the Performance index, not the cycle: the edit is launched from
        // a modal on whichever page the user was already on, so landing them on a
        // different page than they started from reads as a redirect they did not ask for.
        return redirect()->route('performance.index')->with('success', 'Review cycle updated.');
    }

    /* ── REVIEWS INDEX ── */
    public function reviewsIndex()
    {
        $reviews = DB::table('performance_reviews as pr')
            ->join('employees as e', 'pr.employee_id', '=', 'e.employee_id')
            ->join('review_cycles as rc', 'pr.cycle_id', '=', 'rc.cycle_id')
            ->leftJoin('employees as r', 'pr.reviewer_id', '=', 'r.employee_id')
            ->select('pr.*',
                DB::raw("CONCAT(e.first_name,' ',e.last_name) AS employee_name"),
                DB::raw("CONCAT(COALESCE(r.first_name,''),' ',COALESCE(r.last_name,'')) AS reviewer_name"),
                'e.position_title', 'rc.cycle_name', 'rc.end_date as cycle_end_date');

        $reviews = $this->markScoreable(
            $this->scopeToVisibleReviews($reviews)->orderByDesc('pr.updated_at')->paginate(20)
        );

        return view('performance.reviews.index', compact('reviews'));
    }

    /* ── CREATE REVIEW FORM ── */
    public function createReview(Request $request)
    {
        return view('performance.reviews.create', [
            'employees' => $this->reviewableEmployees(),
            // Ended cycles are excluded, not just non-active ones: a review
            // opened inside a finished cycle is born frozen — ReviewStatus would
            // read it as completed the moment it was saved — so the dropdown must
            // not offer one.
            'cycles' => CycleStatus::whereNotEnded(
                DB::table('review_cycles')->whereIn('status', CycleStatus::OPEN_FOR_REVIEWS)
            )->orderByDesc('start_date')->get(),
            'kpis' => DB::table('kpi_library')->where('is_active', true)->orderBy('kpi_category')->orderBy('kpi_name')->get(),
            'selectedCycle' => $request->query('cycle'),
        ]);
    }

    /**
     * The people this account may start a review for.
     *
     * Everyone gets their direct reports. Admin and HR additionally get the
     * employees the chain cannot cover — no supervisor recorded, a supervisor
     * who is away, whose HIMS account is incomplete, or who is themselves under
     * review in a live cycle.
     * The list is a convenience; storeReview() re-checks the rule against the
     * cycle that was actually chosen, which is stricter than anything that can
     * be known here.
     */
    private function reviewableEmployees()
    {
        $actor = (string) ($this->currentEmployeeId() ?? '');

        $employees = DB::table('employees as e')
            ->join('departments as d', 'e.department_id', '=', 'd.department_id')
            ->leftJoin('employees as s', 'e.supervisor_id', '=', 's.employee_id')
            ->where('e.employment_status', 'active')
            ->where('e.employee_id', '!=', $actor)
            ->select('e.employee_id', 'e.first_name', 'e.last_name', 'e.position_title',
                'e.supervisor_id', 'd.name as department_name',
                DB::raw("CONCAT(COALESCE(s.first_name,''),' ',COALESCE(s.last_name,'')) as supervisor_name"));

        $seesAll = auth()->user()?->seesWholeOrganisation() ?? false;

        $employees->where(function ($q) use ($actor, $seesAll) {
            $q->where('e.supervisor_id', $actor);

            if (! $seesAll) {
                return;
            }

            $q->orWhereNull('e.supervisor_id')
                ->orWhereIn('s.employment_status', ['on_leave', 'suspended', 'resigned'])
                ->orWhereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('users as su')
                        ->whereColumn('su.employee_id', 'e.supervisor_id')
                        ->whereIn('su.role', ['supervisor', 'hr_manager', 'admin']);
                })
                ->orWhereExists(function ($sub) {
                    CycleStatus::whereNotEnded(
                        $sub->select(DB::raw(1))
                            ->from('performance_reviews as spr')
                            ->join('review_cycles as src', 'spr.cycle_id', '=', 'src.cycle_id')
                            ->whereColumn('spr.employee_id', 'e.supervisor_id')
                            ->whereIn('src.status', CycleStatus::OPEN_FOR_REVIEWS),
                        'src.end_date'
                    );
                });
        });

        return $employees->orderBy('e.first_name')->get()->map(function ($employee) use ($actor) {
            // Flagged here rather than recomputed in Blade so the form can warn
            // before submission that this one will be recorded as an exception.
            $employee->outside_chain = $employee->supervisor_id !== $actor;

            return $employee;
        });
    }

    /* ── STORE REVIEW ── */
    public function storeReview(Request $request)
    {
        abort_if(auth()->user()?->isPlatformAdminOnly(), 403, 'System Administrators have read-only access to performance reviews.');

        $request->validate([
            'employee_id' => 'required|string|exists:employees,employee_id',
            'cycle_id' => 'required|string|exists:review_cycles,cycle_id',
            'review_type' => 'required|in:standard,probationary,promotion',
            'exception_reason' => 'nullable|string|max:500',
            'kpi_ids' => 'nullable|array',
            'kpi_ids.*' => 'string|exists:kpi_library,kpi_id',
        ]);

        // The creator is the reviewer, always. There is no "assign someone else"
        // field: authority to write a review is the acting identity's, and it
        // cannot be handed to a person who never agreed to hold it.
        $reviewerId = $this->currentEmployeeId();

        if (! $reviewerId) {
            return back()->withInput()->with('error', 'Your account is not linked to an employee record, so it cannot author a review.');
        }

        if ($reviewerId === $request->employee_id) {
            return back()->withInput()->with('error', 'You cannot review yourself.');
        }

        // The dropdown already hides ended cycles, but the dropdown is a
        // convenience and a POST is not obliged to have used it. A review created
        // in a cycle whose end date has passed is frozen the instant it exists —
        // ReviewStatus would read it as completed and no one could ever score it —
        // so it is refused here rather than created as a dead row.
        if (CycleStatus::hasEnded(DB::table('review_cycles')->where('cycle_id', $request->cycle_id)->value('end_date'))) {
            return back()->withInput()->with('error', 'That review cycle has ended, so no new reviews can be opened in it.');
        }

        $exceptionBasis = null;

        if (! $this->isLegitimateReviewerFor($request->employee_id)) {
            $exceptionBasis = $this->reviewExceptionBasis($request->employee_id, $request->cycle_id);

            if (! $exceptionBasis) {
                return back()->withInput()->with('error', 'You are not that employee\'s supervisor, so you cannot open their review.');
            }

            if (! trim((string) $request->exception_reason)) {
                return back()->withInput()->with('error', 'Reviewing outside the reporting line needs a reason on the record.');
            }
        }

        // One reviewer, one review, per employee per cycle — whatever the type.
        // A repeat create is an edit: the existing record is where the work goes,
        // not a second row nobody can tell apart from the first. Deliberately
        // ignores `review_type`, so an account cannot file a "standard" and then a
        // "promotion" review on the same person in the same cycle and end up with
        // two of its own opinions counted as two people's.
        $existing = DB::table('performance_reviews')
            ->where('employee_id', $request->employee_id)
            ->where('cycle_id', $request->cycle_id)
            ->where('reviewer_id', $reviewerId)
            ->value('review_id');

        if ($existing) {
            return redirect()->route('performance.reviews.score', $existing)
                ->with('success', 'You already opened a review for this employee in this cycle — continuing where you left off.');
        }

        $reviewId = (string) Str::uuid();

        DB::transaction(function () use ($request, $reviewId, $reviewerId, $exceptionBasis) {
            $reviewState = [
                'review_id' => $reviewId,
                'employee_id' => $request->employee_id,
                'cycle_id' => $request->cycle_id,
                'reviewer_id' => $reviewerId,
                'review_type' => $request->review_type,
                'is_exception_review' => (bool) $exceptionBasis,
                'exception_basis' => $exceptionBasis,
                'exception_reason' => $exceptionBasis ? trim((string) $request->exception_reason) : null,
                'status' => ReviewStatus::DRAFT,
                'created_at' => now(), 'updated_at' => now(),
            ];
            DB::table('performance_reviews')->insert($reviewState);

            // Pre-attach the chosen KPIs so the scoring form has rows to fill.
            foreach ((array) $request->kpi_ids as $kpiId) {
                DB::table('review_kpi_scores')->insert([
                    'score_id' => (string) Str::uuid(),
                    'review_id' => $reviewId,
                    'kpi_id' => $kpiId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            AuditTrail::record('review_created', 'performance_reviews', $reviewId, afterState: [
                'employee_id' => $reviewState['employee_id'],
                'cycle_id' => $reviewState['cycle_id'],
                'reviewer_id' => $reviewState['reviewer_id'],
                'review_type' => $reviewState['review_type'],
                'is_exception_review' => $reviewState['is_exception_review'],
                'status' => $reviewState['status'],
                'kpi_ids' => array_values((array) $request->kpi_ids),
            ]);
        });

        if ($exceptionBasis) {
            // Logged through the existing audit trail, not a second system.
            AuditTrail::record('review_exception', 'performance_reviews', $reviewId, afterState: [
                'employee_id' => $request->employee_id,
                'cycle_id' => $request->cycle_id,
                'reviewer_id' => $reviewerId,
                'exception_basis' => $exceptionBasis,
                'exception_reason' => trim((string) $request->exception_reason),
            ]);
        }

        return redirect()->route('performance.reviews.score', $reviewId)->with('success', 'Review created. Enter KPI scores below.');
    }

    /* ── SCORING FORM ── */
    public function scoreReview($id)
    {
        $review = DB::table('performance_reviews as pr')
            ->join('employees as e', 'pr.employee_id', '=', 'e.employee_id')
            ->join('review_cycles as rc', 'pr.cycle_id', '=', 'rc.cycle_id')
            ->where('pr.review_id', $id)
            ->select('pr.*',
                DB::raw("CONCAT(e.first_name,' ',e.last_name) as employee_name"),
                'e.position_title', 'rc.cycle_name',
                'rc.end_date as cycle_end_date')
            ->first();

        abort_if(! $review, 404);

        // One review, one reviewer. Role got you as far as the route; your name
        // on this row is what gets you the form. Everyone else — the subject,
        // their colleagues, an admin who is not the reviewer — reads it on the
        // show page instead.
        abort_unless(
            $this->canScoreReview($review),
            403,
            'Only the reviewer named on this review can score it.'
        );

        // Past the cycle's end date the scores are evidence, not a draft. Sent to
        // the show page rather than 403'd because that page is the read-only view
        // of exactly what they came to look at.
        if ($this->reviewIsFrozen($review)) {
            return redirect()->route('performance.show', $id)
                ->with('error', 'This review closed when its cycle ended and can no longer be edited.');
        }

        $scores = DB::table('review_kpi_scores as rks')
            ->join('kpi_library as k', 'rks.kpi_id', '=', 'k.kpi_id')
            ->where('rks.review_id', $id)
            ->select('rks.*', 'k.kpi_name', 'k.kpi_category', 'k.description', 'k.target_value', 'k.unit', 'k.weight')
            ->orderBy('k.kpi_category')->orderBy('k.kpi_name')->get();

        $availableKpis = DB::table('kpi_library')
            ->where('is_active', true)
            ->whereNotIn('kpi_id', $scores->pluck('kpi_id')->all() ?: [''])
            ->orderBy('kpi_category')->orderBy('kpi_name')->get();

        // The shares are of the scores as last saved, not as currently typed —
        // there is no JS recalculation on this form. That is why each row reads
        // "counts N% of the score" rather than promising what it will become.
        //
        // displayShares(), not shares(): a reviewer reads these figures down the
        // column and adds them up, so the printed integers have to total 100
        // rather than each rounding on its own.
        $weight_shares = KpiWeighting::displayShares($scores);
        $rated_count = KpiWeighting::ratedCount($scores);

        return view('performance.reviews.score', compact('review', 'scores', 'availableKpis',
            'weight_shares', 'rated_count'));
    }

    /* ── SAVE SCORES ── */
    public function saveScores(Request $request, $id)
    {
        $review = DB::table('performance_reviews as pr')
            ->join('review_cycles as rc', 'pr.cycle_id', '=', 'rc.cycle_id')
            ->where('pr.review_id', $id)
            ->select('pr.*', 'rc.end_date as cycle_end_date')
            ->first();

        abort_if(! $review, 404);

        // Being admin, HR or a supervisor got you through the route middleware.
        // Writing the scores needs your name on this review.
        abort_unless(
            $this->canScoreReview($review),
            403,
            'Only the reviewer named on this review can score it.'
        );

        // Checked here as well as on the form, and this is the one that matters:
        // the form check is a courtesy to whoever left a tab open, this is what
        // makes the freeze real against a replayed POST.
        if ($this->reviewIsFrozen($review)) {
            return redirect()->route('performance.show', $id)
                ->with('error', 'This review closed when its cycle ended and can no longer be edited.');
        }

        $request->validate([
            'scores' => 'nullable|array',
            'scores.*.supervisor_score' => 'nullable|numeric|min:1|max:5',
            'scores.*.comments' => 'nullable|string|max:1000',
            'add_kpi_ids' => 'nullable|array',
            'add_kpi_ids.*' => 'string|exists:kpi_library,kpi_id',
            'strengths_text' => 'nullable|string|max:2000',
            'improvements_text' => 'nullable|string|max:2000',
            // Only the two a person may set. `completed` is not on this list
            // because it is not anybody's to choose — the cycle's end date
            // decides it. Posting it fails validation rather than being quietly
            // ignored, so a hand-crafted request gets an answer instead of a
            // silent no-op.
            'status' => 'required|in:'.implode(',', ReviewStatus::SETTABLE),
        ]);

        $wasPreviouslySentFinal = ($review->payroll_sync_status ?? null) === PayrollRatingSyncService::SYNC_SENT
            && ($review->payroll_last_payload_status ?? null) === 'final';
        $wasFailedSync = ($review->payroll_sync_status ?? null) === PayrollRatingSyncService::SYNC_FAILED;

        DB::transaction(function () use ($request, $id) {
            $before = $this->scoreAuditState($id);

            foreach ((array) $request->input('add_kpi_ids') as $kpiId) {
                $exists = DB::table('review_kpi_scores')->where('review_id', $id)->where('kpi_id', $kpiId)->exists();
                if (! $exists) {
                    DB::table('review_kpi_scores')->insert([
                        'score_id' => (string) Str::uuid(),
                        'review_id' => $id,
                        'kpi_id' => $kpiId,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }

            foreach ((array) $request->input('scores') as $scoreId => $row) {
                $target = DB::table('review_kpi_scores')->where('score_id', $scoreId)->where('review_id', $id)->first();
                if (! $target) {
                    continue;
                }

                $supervisor = $this->cleanScore($row['supervisor_score'] ?? null);

                DB::table('review_kpi_scores')->where('score_id', $scoreId)->update([
                    'supervisor_score' => $supervisor,
                    // `weighted_score` is the reviewer's score, unchanged. The
                    // column outlives the 50/30/20 blend it was named for because
                    // CompetencyGapAnalysisService and the gap-analysis employee
                    // view read it as "the score for this KPI", which is still
                    // exactly what it holds.
                    'weighted_score' => $supervisor,
                    'comments' => $row['comments'] ?? null,
                    'updated_at' => now(),
                ]);
            }

            $this->recalculateReviewTotals($id, [
                'strengths_text' => $request->input('strengths_text'),
                'improvements_text' => $request->input('improvements_text'),
                'status' => $request->input('status'),
            ]);

            // Score, comments, roll-ups and status move together. Capturing the
            // two snapshots in this transaction means the named reviewer owns
            // one coherent change instead of several partial audit events.
            AuditTrail::record(
                'review_scores_updated',
                'performance_reviews',
                $id,
                beforeState: $before,
                afterState: $this->scoreAuditState($id),
            );
        });

        $newStatus = $request->input('status');
        $syncWarning = null;

        if ($newStatus === ReviewStatus::FINISHED) {
            $hasScore = DB::table('performance_reviews')->where('review_id', $id)->value('overall_score') !== null;
            if ($hasScore) {
                $syncResult = $this->payrollSync->syncReview($id, cancelled: false);
                if (! $syncResult['success']) {
                    $syncWarning = 'Scores saved, but Payroll sync failed: '.$syncResult['message'];
                }
            }
        } elseif ($wasPreviouslySentFinal) {
            $syncResult = $this->payrollSync->syncReview($id, cancelled: true);
            if (! $syncResult['success']) {
                $syncWarning = 'Review reopened as draft, but Payroll cancellation failed: '.$syncResult['message'];
            }
        } elseif ($wasFailedSync) {
            DB::table('performance_reviews')->where('review_id', $id)->update([
                'payroll_sync_status' => PayrollRatingSyncService::SYNC_NOT_SENT,
                'payroll_sync_error' => null,
            ]);
        }

        $message = $newStatus === ReviewStatus::FINISHED
            ? 'Review marked as finished. You can still edit it until the cycle ends.'
            : 'Draft saved.';

        $redirect = redirect()->route('performance.show', $id)->with('success', $message);

        return $syncWarning ? $redirect->with('warning', $syncWarning) : $redirect;
    }

    /**
     * Push unsent/failed (or all recent) final performance ratings to Payroll.
     */
    public function syncPayrollRatings(Request $request)
    {
        $forceResend = $request->boolean('force');
        $lastPeriods = $request->boolean('all_periods') ? null : 2;

        $result = $this->payrollSync->syncPendingBatch($forceResend, $lastPeriods);

        return redirect()->route('performance.index')
            ->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    /** The reviewer-controlled portion of a review, kept as one audit payload. */
    private function scoreAuditState(string $reviewId): array
    {
        $review = DB::table('performance_reviews')->where('review_id', $reviewId)->first([
            'review_id', 'status', 'supervisor_rating', 'overall_score',
            'strengths_text', 'improvements_text', 'signed_at', 'digital_signature',
        ]);

        $scores = DB::table('review_kpi_scores')
            ->where('review_id', $reviewId)
            ->orderBy('score_id')
            ->get(['score_id', 'kpi_id', 'supervisor_score', 'weighted_score', 'comments'])
            ->map(fn ($score) => (array) $score)
            ->all();

        return [
            'review' => $review ? (array) $review : null,
            'kpi_scores' => $scores,
        ];
    }

    /**
     * Empty form fields are absent scores, not zeroes.
     */
    private function cleanScore($value): ?float
    {
        return $value === null || $value === '' ? null : (float) $value;
    }

    /**
     * Roll the per-KPI scores up onto the parent review, honouring each KPI's
     * weight from kpi_library.
     *
     * `supervisor_rating` is never posted — it is the plain average of the
     * per-KPI scores, while `overall_score` is the same numbers weighted by each
     * KPI's importance. Two questions, two answers: "how did they do across the
     * board" and "how did they do on what matters".
     *
     * `$extra` carries only the fields the reviewer is entitled to set. A field
     * absent from the array is left exactly as stored.
     */
    private function recalculateReviewTotals(string $reviewId, array $extra = []): void
    {
        $rows = DB::table('review_kpi_scores as rks')
            ->join('kpi_library as k', 'rks.kpi_id', '=', 'k.kpi_id')
            ->where('rks.review_id', $reviewId)
            ->select('rks.supervisor_score', 'rks.weighted_score', 'k.weight')
            ->get();

        $scores = $rows->pluck('supervisor_score')->filter(fn ($v) => $v !== null);

        $weightedSum = 0.0;
        $weightTotal = 0.0;

        foreach ($rows as $row) {
            if ($row->weighted_score !== null) {
                // KpiWeighting owns the `weight ?: 1` rule so the percentage the
                // review screens print is the same coefficient applied here.
                $w = KpiWeighting::effectiveWeight($row->weight);
                $weightedSum += ((float) $row->weighted_score) * $w;
                $weightTotal += $w;
            }
        }

        $update = [
            'supervisor_rating' => $scores->isEmpty() ? null : round((float) $scores->avg(), 2),
            'overall_score' => $weightTotal > 0 ? round($weightedSum / $weightTotal, 2) : null,
            'updated_at' => now(),
        ];

        if (array_key_exists('strengths_text', $extra)) {
            $update['strengths_text'] = $extra['strengths_text'];
        }

        if (array_key_exists('improvements_text', $extra)) {
            $update['improvements_text'] = $extra['improvements_text'];
        }

        if (array_key_exists('status', $extra)) {
            $update['status'] = $extra['status'];
        }

        // Signed on `finished`, which is the reviewer saying they are done — the
        // last moment a person actively attests to the contents. `completed`
        // cannot sign anything: no human is present when a date rolls over, and a
        // signature nobody stood behind is worse than none. Re-signed on every
        // finish, because a finished review stays editable and the signature must
        // cover what it currently says rather than an earlier version of it.
        if (($extra['status'] ?? null) === ReviewStatus::FINISHED) {
            $update['signed_at'] = now();
            $update['digital_signature'] = hash('sha256', $reviewId.'|'.($this->currentEmployeeId() ?? 'system').'|'.now()->toIso8601String());
        }

        // Back to draft withdraws the sign-off with it. Leaving the old signature
        // in place would leave a review that reads as attested while its author
        // has openly reopened it.
        if (($extra['status'] ?? null) === ReviewStatus::DRAFT) {
            $update['signed_at'] = null;
            $update['digital_signature'] = null;
        }

        DB::table('performance_reviews')->where('review_id', $reviewId)->update($update);
    }

    public function storeGoal(Request $request, $reviewId)
    {
        $review = DB::table('performance_reviews')->where('review_id', $reviewId)->first();
        abort_if(! $review, 404);

        $request->validate([
            'goal_title' => 'required|string|max:300',
            'goal_description' => 'nullable|string',
            'target_date' => 'nullable|date',
            'progress_pct' => 'nullable|integer|min:0|max:100',
            'status' => 'nullable|in:not_started,in_progress,achieved,not_achieved',
        ]);

        $goalId = (string) Str::uuid();

        DB::table('review_goals')->insert([
            'goal_id' => $goalId,
            'review_id' => $reviewId,
            'employee_id' => $review->employee_id,
            'goal_title' => $request->goal_title,
            'goal_description' => $request->goal_description ?: $request->goal_title,
            'target_date' => $request->target_date ?: null,
            'progress_pct' => $request->progress_pct ?? 0,
            'status' => $request->status ?: 'not_started',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect()->back()->with('success', 'Review goal added.');
    }

    public function updateGoal(Request $request, $goalId)
    {
        $goal = DB::table('review_goals')->where('goal_id', $goalId)->first();
        abort_if(! $goal, 404);

        $request->validate([
            'progress_pct' => 'nullable|integer|min:0|max:100',
            'status' => 'required|in:not_started,in_progress,achieved,not_achieved',
        ]);

        DB::table('review_goals')->where('goal_id', $goalId)->update([
            'progress_pct' => $request->progress_pct ?? $goal->progress_pct,
            'status' => $request->status,
            'updated_at' => now(),
        ]);

        return redirect()->back()->with('success', 'Goal updated.');
    }

    public function storePip(Request $request, $reviewId)
    {
        $review = DB::table('performance_reviews')->where('review_id', $reviewId)->first();
        abort_if(! $review, 404);

        $request->validate([
            'start_date' => 'required|date',
            'target_end_date' => 'required|date|after_or_equal:start_date',
            'action_steps' => 'required',
            'notes' => 'nullable|string',
        ]);

        $actionSteps = is_array($request->action_steps)
            ? $request->action_steps
            : array_values(array_filter(array_map('trim', explode("\n", (string) $request->action_steps))));

        $pipId = (string) Str::uuid();

        DB::table('performance_improvement_plans')->insert([
            'pip_id' => $pipId,
            'employee_id' => $review->employee_id,
            'triggered_by_review' => $reviewId,
            'status' => 'initiated',
            'action_steps' => json_encode($actionSteps),
            'start_date' => $request->start_date,
            'target_end_date' => $request->target_end_date,
            'supervisor_id' => $review->reviewer_id,
            'notes' => $request->notes,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect()->back()->with('success', 'Performance Improvement Plan initiated.');
    }

    public function updatePip(Request $request, $pipId)
    {
        $pip = DB::table('performance_improvement_plans')->where('pip_id', $pipId)->first();
        abort_if(! $pip, 404);

        $request->validate([
            'status' => 'required|in:initiated,active,completed,extended,failed',
            'actual_end_date' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        DB::table('performance_improvement_plans')->where('pip_id', $pipId)->update([
            'status' => $request->status,
            'actual_end_date' => $request->actual_end_date ?: ($request->status === 'completed' ? now()->toDateString() : null),
            'notes' => $request->notes ?? $pip->notes,
            'updated_at' => now(),
        ]);

        return redirect()->back()->with('success', 'Performance Improvement Plan updated.');
    }

    public function kpiIndex(Request $request)
    {
        $search = $request->query('search');
        $category = $request->query('category');
        $status = $request->query('status');

        $categories = DB::table('kpi_library')->distinct()->pluck('kpi_category')->filter()->values();

        $kpis = DB::table('kpi_library')
            ->when($search, fn ($q) => $q->where(function ($sub) use ($search) {
                $sub->where('kpi_name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            }))
            ->when($category, fn ($q) => $q->where('kpi_category', $category))
            ->when($status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($status === 'inactive', fn ($q) => $q->where('is_active', false))
            ->orderBy('kpi_category')
            ->orderBy('kpi_name')
            ->paginate(25);

        return view('performance.kpis.index', compact('kpis', 'categories', 'search', 'category', 'status'));
    }

    public function kpiStore(Request $request)
    {
        $validated = $request->validate([
            'kpi_name' => 'required|string|max:200|unique:kpi_library,kpi_name',
            'kpi_category' => 'required|string|max:30',
            'description' => 'nullable|string|max:1000',
            'target_value' => 'nullable|numeric',
            'unit' => 'nullable|string|max:30',
            'weight' => 'nullable|numeric|min:0.1|max:5',
            'is_active' => 'nullable|boolean',
        ]);

        $kpiId = (string) Str::uuid();

        DB::table('kpi_library')->insert([
            'kpi_id' => $kpiId,
            'kpi_name' => $validated['kpi_name'],
            'kpi_category' => $validated['kpi_category'],
            'description' => $validated['description'] ?? null,
            'target_value' => $validated['target_value'] ?? null,
            'unit' => $validated['unit'] ?? null,
            'weight' => $validated['weight'] ?? 1.00,
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditTrail::record('kpi_created', 'kpi_library', $kpiId, afterState: $validated);

        return redirect()->route('performance.kpis.index')->with('success', 'KPI successfully added to library.');
    }

    public function kpiUpdate(Request $request, $id)
    {
        $kpi = DB::table('kpi_library')->where('kpi_id', $id)->first();
        abort_if(! $kpi, 404);

        $validated = $request->validate([
            'kpi_name' => 'required|string|max:200|unique:kpi_library,kpi_name,'.$id.',kpi_id',
            'kpi_category' => 'required|string|max:30',
            'description' => 'nullable|string|max:1000',
            'target_value' => 'nullable|numeric',
            'unit' => 'nullable|string|max:30',
            'weight' => 'nullable|numeric|min:0.1|max:5',
            'is_active' => 'nullable|boolean',
        ]);

        $after = [
            'kpi_name' => $validated['kpi_name'],
            'kpi_category' => $validated['kpi_category'],
            'description' => $validated['description'] ?? null,
            'target_value' => $validated['target_value'] ?? null,
            'unit' => $validated['unit'] ?? null,
            'weight' => $validated['weight'] ?? 1.00,
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            'updated_at' => now(),
        ];

        DB::table('kpi_library')->where('kpi_id', $id)->update($after);
        AuditTrail::record('kpi_updated', 'kpi_library', $id, beforeState: (array) $kpi, afterState: $after);

        return redirect()->route('performance.kpis.index')->with('success', 'KPI updated successfully.');
    }

    public function kpiToggleStatus($id)
    {
        $kpi = DB::table('kpi_library')->where('kpi_id', $id)->first();
        abort_if(! $kpi, 404);

        $newStatus = ! (bool) ($kpi->is_active ?? true);
        DB::table('kpi_library')->where('kpi_id', $id)->update([
            'is_active' => $newStatus,
            'updated_at' => now(),
        ]);

        AuditTrail::record('kpi_status_toggled', 'kpi_library', $id, afterState: [
            'kpi_name' => $kpi->kpi_name,
            'is_active' => $newStatus,
        ]);

        return redirect()->route('performance.kpis.index')->with('success', 'KPI '.($newStatus ? 'activated.' : 'deactivated.'));
    }

    public function liveStats()
    {
        $activeCycles = CycleStatus::whereNotEnded(
            DB::table('review_cycles')->where('status', CycleStatus::ACTIVE)
        )->count();

        $pendingReviews = DB::table('performance_reviews as pr')
            ->join('review_cycles as rc', 'pr.cycle_id', '=', 'rc.cycle_id')
            ->where('pr.status', '!=', ReviewStatus::FINISHED)
            ->where(fn ($q) => CycleStatus::whereNotEnded($q, 'rc.end_date'))
            ->count();

        $activePips = DB::table('performance_improvement_plans')->where('status', 'active')->count();

        $payrollPending = DB::table('performance_reviews')
            ->where('status', ReviewStatus::FINISHED)
            ->whereNotNull('overall_score')
            ->where(function ($q) {
                $q->whereIn('payroll_sync_status', [PayrollRatingSyncService::SYNC_NOT_SENT, PayrollRatingSyncService::SYNC_FAILED])
                    ->orWhereNull('payroll_sync_status');
            })
            ->count();

        $payrollFailed = DB::table('performance_reviews')
            ->where('payroll_sync_status', PayrollRatingSyncService::SYNC_FAILED)
            ->count();

        $payrollSent = DB::table('performance_reviews')
            ->where('payroll_sync_status', PayrollRatingSyncService::SYNC_SENT)
            ->where('payroll_last_payload_status', 'final')
            ->count();

        return response()->json([
            'active_cycles' => $activeCycles,
            'pending_reviews' => $pendingReviews,
            'active_pips' => $activePips,
            'payroll_pending' => $payrollPending,
            'payroll_failed' => $payrollFailed,
            'payroll_sent' => $payrollSent,
            'updated_at' => now()->format('H:i:s'),
        ]);
    }
}
