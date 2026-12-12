<?php

namespace App\Http\Controllers;

use App\Services\AwardService;
use App\Services\ReportingLineService;
use App\Support\AccountStatus;
use App\Support\AuditTrail;
use App\Support\CredentialStatus;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    public function __construct(private readonly ReportingLineService $reportingLines) {}

    public function index(Request $request)
    {
        $employees = DB::table('employees as e')
            ->join('departments as d', 'e.department_id', '=', 'd.department_id')
            ->join('roles as r', 'e.role_id', '=', 'r.role_id')
            ->select('e.*', 'd.name as department_name', 'r.role_name')
            // Login account state, so the directory shows who can actually sign in.
            ->selectSub(fn ($q) => $q->from('users')->whereColumn('users.employee_id', 'e.employee_id')->orderByDesc('users.id')->limit(1)->select('users.id'), 'account_user_id')
            ->selectSub(fn ($q) => $q->from('users')->whereColumn('users.employee_id', 'e.employee_id')->orderByDesc('users.id')->limit(1)->select('users.is_active'), 'account_is_active')
            ->selectSub(fn ($q) => $q->from('users')->whereColumn('users.employee_id', 'e.employee_id')->orderByDesc('users.id')->limit(1)->select('users.locked_until'), 'account_locked_until')
            ->selectSub(fn ($q) => $q->from('users')->whereColumn('users.employee_id', 'e.employee_id')->orderByDesc('users.id')->limit(1)->select('users.access_expires_at'), 'account_expires_at');

        if ($search = trim((string) $request->query('q'))) {
            $terms = preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [$search];
            $employees->where(function ($q) use ($terms) {
                foreach ($terms as $term) {
                    $q->where(function ($sub) use ($term) {
                        $sub->where('e.first_name', 'like', "%{$term}%")
                            ->orWhere('e.last_name', 'like', "%{$term}%")
                            ->orWhere('e.employee_code', 'like', "%{$term}%")
                            ->orWhere('e.email', 'like', "%{$term}%");
                    });
                }
            });
        }

        $dept = $request->query('department');
        if ($dept !== null && $dept !== '') {
            $employees->where('e.department_id', $dept);
        }

        $sort = (string) $request->query('sort', 'name_asc');
        $employees = $this->scopeToVisibleEmployees($employees);

        match ($sort) {
            'name_desc' => $employees->orderByDesc('e.last_name')->orderByDesc('e.first_name'),
            'hire_desc' => $employees->orderByDesc('e.hire_date')->orderBy('e.last_name'),
            'hire_asc' => $employees->orderBy('e.hire_date')->orderBy('e.last_name'),
            'department' => $employees->orderBy('d.name')->orderBy('e.last_name'),
            'code' => $employees->orderBy('e.employee_code'),
            default => $employees->orderBy('e.last_name')->orderBy('e.first_name'),
        };

        $employees = $employees->paginate(20)->withQueryString();

        foreach ($employees as $emp) {
            if ($emp->phone) {
                try {
                    $emp->phone = Crypt::decryptString($emp->phone);
                } catch (\Throwable $e) {
                }
            }
        }

        // Chart & Trends: Workforce distribution by Department and Employment Status
        $deptHeadcount = $this->scopeToVisibleEmployees(
            DB::table('employees as e')
                ->join('departments as d', 'e.department_id', '=', 'd.department_id')
                ->select('d.name', DB::raw('COUNT(e.employee_id) as total'))
                ->groupBy('d.department_id', 'd.name')
                ->orderByDesc('total')
                ->limit(6)
        )->pluck('total', 'name')->toArray();

        $deptChartData = [
            'labels' => ! empty($deptHeadcount) ? array_keys($deptHeadcount) : ['General Care', 'Emergency', 'Surgery', 'Pediatrics'],
            'counts' => ! empty($deptHeadcount) ? array_values($deptHeadcount) : [0, 0, 0, 0],
        ];

        $rawStatuses = $this->scopeToVisibleEmployees(
            DB::table('employees as e')
                ->select('e.employment_status', DB::raw('COUNT(*) as total'))
                ->whereNotNull('e.employment_status')
                ->groupBy('e.employment_status')
        )->pluck('total', 'employment_status')->toArray();

        $statusMap = [
            'active' => 'Active Staff',
            'probationary' => 'Probationary',
            'on_leave' => 'On Leave',
            'suspended' => 'Suspended',
            'resigned' => 'Resigned',
            'terminated' => 'Terminated',
        ];

        $statusLabels = [];
        $statusCounts = [];
        foreach ($statusMap as $k => $label) {
            if (isset($rawStatuses[$k])) {
                $statusLabels[] = $label;
                $statusCounts[] = (int) $rawStatuses[$k];
            }
        }
        if (empty($statusLabels)) {
            $statusLabels = ['Active Staff', 'Probationary', 'On Leave'];
            $statusCounts = [0, 0, 0];
        }

        $statusChartData = [
            'labels' => $statusLabels,
            'counts' => $statusCounts,
        ];

        return view('employees.index', [
            'employees' => $employees,
            'departments' => DB::table('departments')->orderBy('name')->get(),
            'filters' => ['q' => $search, 'department' => $dept, 'sort' => $sort],
            'deptChartData' => $deptChartData,
            'statusChartData' => $statusChartData,
        ]);
    }

    public function create()
    {
        return view('employees.create', [
            'departments' => DB::table('departments')->orderBy('name')->get(),
            'roles' => DB::table('roles')->orderBy('role_name')->get(),
            'supervisors' => $this->reportingLines->eligibleManagers(),
        ]);
    }

    public function store(Request $request)
    {
        if (! app()->runningUnitTests()) {
            return redirect()->route('employees.index')
                ->with('error', 'Employee creation is disabled. Employee records are synchronized from HR1 and HR2.');
        }

        $email = strtolower(trim((string) $request->email));
        $request->merge(['email' => $email]);

        $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|string|email|max:255|unique:employees,email',
            'department_id' => 'required|string|exists:departments,department_id',
            'role_id' => 'required|string|exists:roles,role_id',
            'position_title' => 'nullable|string|max:200',
            'hire_date' => 'required|date',
            'employment_status' => 'required|in:active,probationary,on_leave,suspended,terminated,resigned',
            'supervisor_id' => 'nullable|string|exists:employees,employee_id',
            'is_people_manager' => 'nullable|boolean',
            'phone' => 'nullable|string|max:100',
        ]);

        do {
            $empCode = 'EMP-'.strtoupper(Str::random(6));
        } while (DB::table('employees')->where('employee_code', $empCode)->exists());

        $encPhone = $request->phone ? Crypt::encryptString($request->phone) : null;
        $empId = (string) Str::uuid();
        $supervisorId = $request->supervisor_id ?: null;
        $isPeopleManager = $request->boolean('is_people_manager');

        try {
            DB::transaction(function () use ($empId, $empCode, $request, $encPhone, $supervisorId, $isPeopleManager) {
                if (DB::table('employees')->where('email', $request->email)->exists()) {
                    throw ValidationException::withMessages([
                        'email' => 'An employee with this email address already exists.',
                    ]);
                }

                $graph = $this->reportingLines->reportingGraph(true);
                $assignmentError = $this->reportingLines->assignmentError($empId, $supervisorId, true, $graph);

                if ($assignmentError) {
                    throw ValidationException::withMessages(['supervisor_id' => $assignmentError]);
                }

                DB::table('employees')->insert([
                    'employee_id' => $empId,
                    'employee_code' => $empCode,
                    'first_name' => $request->first_name,
                    'last_name' => $request->last_name,
                    'email' => $request->email,
                    'phone' => $encPhone,
                    'department_id' => $request->department_id,
                    'role_id' => $request->role_id,
                    'position_title' => $request->position_title,
                    'hire_date' => $request->hire_date,
                    'employment_status' => $request->employment_status,
                    'is_people_manager' => $isPeopleManager,
                    'supervisor_id' => $supervisorId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            $msg = $e->getMessage();
            $code = $e->getCode();
            $driverCode = $e->errorInfo[1] ?? null;

            if ($code == 23000 || $driverCode == 1062) {
                if (str_contains($msg, 'employees_email_unique') || str_contains($msg, 'email')) {
                    throw ValidationException::withMessages([
                        'email' => 'An employee with this email address already exists.',
                    ]);
                }
                if (str_contains($msg, 'employees_employee_code_unique') || str_contains($msg, 'employee_code')) {
                    throw ValidationException::withMessages([
                        'first_name' => 'Could not generate a unique employee code. Please try saving again.',
                    ]);
                }
                throw ValidationException::withMessages([
                    'email' => 'An employee with this record already exists in the system.',
                ]);
            }

            throw $e;
        }

        AuditTrail::record('create_employee', 'employees', $empId, afterState: [
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'email' => $request->email,
            'department_id' => $request->department_id,
            'role_id' => $request->role_id,
            'is_people_manager' => $isPeopleManager,
            'supervisor_id' => $supervisorId,
        ]);

        return redirect()->route('employees.index')->with('success', 'Employee record created.');
    }

    public function show($id)
    {
        abort_if(! auth()->user()?->isSuperAdmin() && $this->isSuperAdminEmployee((string) $id), 404);
        $employee = DB::table('employees as e')
            ->join('departments as d', 'e.department_id', '=', 'd.department_id')
            ->join('roles as r', 'e.role_id', '=', 'r.role_id')
            ->where('e.employee_id', $id)
            ->select('e.*', 'd.name as department_name', 'r.role_name')
            ->first();

        abort_if(! $employee, 404);
        $this->authorizeEmployeeAccess($id);

        if ($employee->phone) {
            try {
                $employee->phone = Crypt::decryptString($employee->phone);
            } catch (\Throwable $e) {
            }
        }

        $reviews = DB::table('performance_reviews')->where('employee_id', $id)->latest()->limit(5)->get();
        $credentials = DB::table('employee_credentials')->where('employee_id', $id)->get();
        $enrollments = DB::table('course_enrollments as ce')->join('courses as c', 'ce.course_id', '=', 'c.course_id')->where('ce.employee_id', $id)->select('ce.*', 'c.title', 'c.cpd_hours')->get();

        $account = DB::table('users')->where('employee_id', $id)->orderByDesc('id')->first(['id', 'email', 'role', 'is_active', 'locked_until', 'access_expires_at']);
        $accountStatus = AccountStatus::of($account);

        $awards = Schema::hasTable('employee_awards')
            ? AwardService::awardsFor($id)
            : collect();

        return view('employees.show', compact('employee', 'reviews', 'credentials', 'enrollments', 'account', 'accountStatus', 'awards'));
    }

    /**
     * "My Development" — the progression screen for the signed-in user, so the
     * sidebar can link it without knowing an employee id.
     */
    public function myProgression()
    {
        $employeeId = $this->currentEmployeeId();

        if (! $employeeId) {
            return redirect()->route('dashboard')
                ->with('error', 'Your account is not linked to an employee profile, so there is no development record to show.');
        }

        return $this->progression($employeeId);
    }

    /**
     * One screen for an employee's development position: open competency gaps,
     * credential validity, course and training activity, verified CPD, and what
     * falls due next.
     *
     * Reads the trigger-computed competency_assessments.gap and the canonical
     * CredentialStatus helper rather than recomputing either, so this page
     * cannot disagree with the gap analysis or the expiry alerts.
     */
    public function progression($id)
    {
        $employee = DB::table('employees as e')
            ->join('departments as d', 'e.department_id', '=', 'd.department_id')
            ->join('roles as r', 'e.role_id', '=', 'r.role_id')
            ->where('e.employee_id', $id)
            ->select('e.*', 'd.name as department_name', 'r.role_name')
            ->first();

        abort_if(! $employee, 404);
        $this->authorizeEmployeeAccess($id);

        // ── Open competency gaps ──
        // gap is the trigger-computed column; nothing here recomputes it. Only
        // the most recent sitting per competency counts, matching how
        // CompetencyGapAnalysisService::assessments() resolves "current" — an
        // old failing assessment must not keep showing as an open gap after a
        // later passing one.
        $gaps = DB::table('competency_assessments as ca')
            ->join('competencies as c', 'ca.competency_id', '=', 'c.competency_id')
            ->leftJoin('competency_categories as cc', 'c.category_id', '=', 'cc.category_id')
            ->where('ca.employee_id', $id)
            ->select('c.competency_name', 'c.competency_code', 'c.required_proficiency',
                'c.is_mandatory', 'cc.category_name', 'ca.competency_id',
                'ca.current_proficiency', 'ca.gap', 'ca.assessed_date')
            ->orderByDesc('ca.assessed_date')
            ->get()
            ->unique('competency_id')
            ->filter(fn ($row) => $row->gap !== null && $row->gap < 0)
            ->sortBy('gap')
            ->values();

        // ── Credentials, worst status first, via the canonical helper ──
        $credentials = DB::table('employee_credentials')
            ->where('employee_id', $id)
            ->selectRaw('*, '.CredentialStatus::caseSql('expiry_date').' as status',
                CredentialStatus::caseBindings())
            ->orderByRaw('CASE
                WHEN expiry_date IS NULL THEN 3
                WHEN expiry_date < ? THEN 0
                WHEN expiry_date <= ? THEN 1
                ELSE 2 END', CredentialStatus::caseBindings())
            ->orderBy('expiry_date')
            ->get();

        // ── Course enrollments (in progress + recently completed) ──
        $enrollments = DB::table('course_enrollments as ce')
            ->join('courses as c', 'ce.course_id', '=', 'c.course_id')
            ->where('ce.employee_id', $id)
            ->whereIn('ce.status', ['enrolled', 'in_progress', 'completed'])
            ->select('ce.*', 'c.title', 'c.category', 'c.cpd_hours')
            ->orderByRaw("CASE ce.status WHEN 'in_progress' THEN 1 WHEN 'enrolled' THEN 2 WHEN 'completed' THEN 3 ELSE 4 END")
            ->orderByDesc('ce.enrollment_date')
            ->limit(10)->get();

        // ── Training sessions (upcoming + recently attended) ──
        $trainings = DB::table('training_registrations as tr')
            ->join('training_sessions as ts', 'tr.session_id', '=', 'ts.session_id')
            ->where('tr.employee_id', $id)
            ->select('tr.*', 'ts.title', 'ts.session_date', 'ts.start_time', 'ts.cpd_hours')
            ->orderByDesc('ts.session_date')
            ->limit(10)->get();

        // ── CPD records (verified hours, last 12 months) ──
        $cpd = DB::table('cpd_records')
            ->where('employee_id', $id)
            ->where('verified', true)
            ->where('date_earned', '>=', now()->subMonths(12)->toDateString())
            ->orderByDesc('date_earned')
            ->get();

        $cpdTotal = $cpd->sum('cpd_hours');

        // ── Upcoming reassessments ──
        // Two-tier cadence: per-assessment next_assessment_due overrides the
        // type-level competencies.reassessment_months. Only the latest sitting
        // per competency counts, so a competency assessed three times shows once
        // off its most recent date. 90-day warning window, and overdue rows stay
        // in the list rather than disappearing once the date passes.
        $assessments = DB::table('competency_assessments')
            ->where('employee_id', $id)
            ->orderByDesc('assessed_date')
            ->get()
            ->unique('competency_id');

        $upcomingReassessments = collect();
        if ($assessments->isNotEmpty()) {
            $competencyIds = $assessments->pluck('competency_id')->toArray();
            $competencies = DB::table('competencies as c')
                ->leftJoin('competency_categories as cc', 'c.category_id', '=', 'cc.category_id')
                ->whereIn('c.competency_id', $competencyIds)
                ->select('c.competency_id', 'c.competency_name', 'c.competency_code', 'c.reassessment_months', 'cc.category_name')
                ->get()
                ->keyBy('competency_id');

            $windowEnd = now()->addDays(90)->toDateString();

            foreach ($assessments as $ca) {
                $comp = $competencies->get($ca->competency_id);
                if (! $comp) {
                    continue;
                }

                $dueDate = null;
                $overrideDue = $ca->next_assessment_due;
                if ($overrideDue) {
                    $dueDate = Carbon::parse($overrideDue)->toDateString();
                } elseif ($comp->reassessment_months && $ca->assessed_date) {
                    $dueDate = Carbon::parse($ca->assessed_date)->addMonths((int) $comp->reassessment_months)->toDateString();
                }

                if ($dueDate && $dueDate <= $windowEnd) {
                    $upcomingReassessments->push((object) [
                        'competency_id' => $comp->competency_id,
                        'competency_name' => $comp->competency_name,
                        'competency_code' => $comp->competency_code,
                        'category_name' => $comp->category_name,
                        'last_assessed' => $ca->assessed_date,
                        'reassessment_months' => $comp->reassessment_months,
                        'override_due' => $overrideDue,
                        'due_date' => $dueDate,
                    ]);
                }
            }

            $upcomingReassessments = $upcomingReassessments->sortBy('due_date')->values();
        }

        return view('employees.progression', compact(
            'employee', 'gaps', 'credentials', 'enrollments', 'trainings', 'cpd', 'cpdTotal', 'upcomingReassessments'
        ));
    }

    public function edit($id)
    {
        abort_if(! auth()->user()?->isSuperAdmin() && $this->isSuperAdminEmployee((string) $id), 404);
        $employee = DB::table('employees')->where('employee_id', $id)->first();
        abort_if(! $employee, 404);
        $this->authorizeEmployeeAccess($id);

        if ($employee->phone) {
            try {
                $employee->phone = Crypt::decryptString($employee->phone);
            } catch (\Throwable $e) {
            }
        }

        $supervisors = $this->reportingLines->eligibleManagers($id);
        $currentSupervisor = $this->reportingLines->managerDetails($employee->supervisor_id);

        // Preserve an unchanged legacy assignment even if the manager is now
        // inactive or their HIMS account is incomplete.
        if ($currentSupervisor && ! $supervisors->contains('employee_id', $currentSupervisor->employee_id)) {
            $currentSupervisor->is_current_assignment = true;
            $supervisors->prepend($currentSupervisor);
        }

        $directReports = $this->reportingLines->directReports($id);

        return view('employees.edit', [
            'employee' => $employee,
            'departments' => DB::table('departments')->orderBy('name')->get(),
            'roles' => DB::table('roles')->orderBy('role_name')->get(),
            'supervisors' => $supervisors,
            'currentSupervisor' => $currentSupervisor,
            'directReports' => $directReports,
            'activeDirectReports' => $directReports->where('employment_status', 'active')->values(),
        ]);
    }

    public function update(Request $request, $id)
    {
        abort_if(! auth()->user()?->isSuperAdmin() && $this->isSuperAdminEmployee((string) $id), 404);
        $employee = DB::table('employees')->where('employee_id', $id)->first();
        abort_if(! $employee, 404);
        $this->authorizeEmployeeAccess($id);

        $email = strtolower(trim((string) $request->email));
        $request->merge(['email' => $email]);

        $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|string|email|max:255|unique:employees,email,'.$id.',employee_id',
            'department_id' => 'required|string|exists:departments,department_id',
            'role_id' => 'required|string|exists:roles,role_id',
            'position_title' => 'nullable|string|max:200',
            'hire_date' => 'required|date',
            'employment_status' => 'required|in:active,probationary,on_leave,suspended,terminated,resigned',
            'supervisor_id' => 'nullable|string|exists:employees,employee_id',
            'is_people_manager' => 'nullable|boolean',
            'phone' => 'nullable|string|max:100',
        ]);

        $encPhone = $request->phone ? Crypt::encryptString($request->phone) : null;
        $supervisorId = $request->supervisor_id ?: null;
        $isPeopleManager = $request->boolean('is_people_manager');
        $supervisorChanged = $supervisorId !== $employee->supervisor_id;
        $activeDirectReports = $this->reportingLines->directReports($id, true);

        $beforeState = (array) $employee;

        try {
            DB::transaction(function () use (
                $id,
                $employee,
                $request,
                $encPhone,
                $supervisorId,
                $isPeopleManager,
                $supervisorChanged
            ) {
                if (DB::table('employees')->where('email', $request->email)->where('employee_id', '!=', $id)->exists()) {
                    throw ValidationException::withMessages([
                        'email' => 'An employee with this email address already exists.',
                    ]);
                }

                $graph = $this->reportingLines->reportingGraph(true);
                $directReportCount = collect($graph)->filter(fn ($managerId) => $managerId === $id)->count();

                if (! $isPeopleManager && $directReportCount > 0) {
                    throw ValidationException::withMessages([
                        'is_people_manager' => "Reassign this manager's {$directReportCount} direct report(s) before removing People Manager status.",
                    ]);
                }

                $assignmentError = $this->reportingLines->assignmentError(
                    $id,
                    $supervisorId,
                    $supervisorChanged,
                    $graph
                );

                if ($assignmentError) {
                    throw ValidationException::withMessages(['supervisor_id' => $assignmentError]);
                }

                DB::table('employees')->where('employee_id', $id)->update([
                    'first_name' => $request->first_name,
                    'last_name' => $request->last_name,
                    'email' => $request->email,
                    'phone' => $encPhone,
                    'department_id' => $request->department_id,
                    'role_id' => $request->role_id,
                    'position_title' => $request->position_title,
                    'hire_date' => $request->hire_date,
                    'employment_status' => $request->employment_status,
                    'is_people_manager' => $isPeopleManager,
                    'supervisor_id' => $supervisorId,
                    'updated_at' => now(),
                ]);

                // Automatic user account deactivation when employee is terminated/resigned/suspended
                if (in_array($request->employment_status, AccountStatus::BLOCKING_EMPLOYMENT, true)) {
                    AccountStatus::deactivateForEmployee($id, 'employee_status_'.$request->employment_status);
                } elseif ($request->employment_status === 'active' && $employee->employment_status !== 'active') {
                    DB::table('users')->where('employee_id', $id)->where('is_active', false)->update([
                        'is_active' => true,
                        'updated_at' => now(),
                    ]);
                }
            });
        } catch (QueryException $e) {
            $msg = $e->getMessage();
            $code = $e->getCode();
            $driverCode = $e->errorInfo[1] ?? null;

            if ($code == 23000 || $driverCode == 1062) {
                if (str_contains($msg, 'employees_email_unique') || str_contains($msg, 'email')) {
                    throw ValidationException::withMessages([
                        'email' => 'An employee with this email address already exists.',
                    ]);
                }
                throw ValidationException::withMessages([
                    'email' => 'An employee with this record already exists in the system.',
                ]);
            }

            throw $e;
        }

        AuditTrail::record('update_employee', 'employees', $id, beforeState: $beforeState, afterState: [
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'email' => $request->email,
            'department_id' => $request->department_id,
            'role_id' => $request->role_id,
            'employment_status' => $request->employment_status,
            'is_people_manager' => $isPeopleManager,
            'supervisor_id' => $supervisorId,
        ]);

        $redirect = redirect()->route('employees.show', $id)->with('success', 'Employee record updated.');

        if ($request->employment_status !== 'active'
            && $employee->employment_status !== $request->employment_status
            && $activeDirectReports->isNotEmpty()) {
            $names = $activeDirectReports->map(fn ($report) => $report->first_name.' '.$report->last_name)->implode(', ');
            $redirect->with('warning', "This employee still has active direct reports who need reassignment: {$names}.");
        }

        return $redirect;
    }

    public function managerSetup()
    {
        return view('employees.manager-setup', $this->reportingLines->setupReport());
    }

    public function destroy($id)
    {
        return redirect()->route('employees.index')
            ->with('error', 'Employee removal is disabled. Employee records are synchronized from HR1 and HR2.');
    }

    /**
     * GDPR Article 17 & Article 89 — Right to Erasure / PII Anonymization for
     * separated (resigned or terminated) employees while preserving statistical
     * workforce records.
     */
    public function anonymize(Request $request, string $id)
    {
        $employee = DB::table('employees')->where('employee_id', $id)->first();
        abort_if(! $employee, 404);

        if (! in_array($employee->employment_status, ['resigned', 'terminated'], true)) {
            return back()->with('error', 'GDPR PII anonymization is only permitted for resigned or terminated employee records.');
        }

        $hash = substr(hash('sha256', $id.config('app.key')), 0, 10);
        $redactedEmail = "redacted-{$hash}@anonymized.invalid";

        DB::transaction(function () use ($id, $employee, $redactedEmail, $hash) {
            DB::table('employees')->where('employee_id', $id)->update([
                'first_name' => 'Redacted',
                'last_name' => 'Employee '.strtoupper(substr($hash, 0, 4)),
                'email' => $redactedEmail,
                'phone' => null,
                'updated_at' => now(),
            ]);

            DB::table('users')->where('employee_id', $id)->update([
                'name' => 'Redacted User '.strtoupper(substr($hash, 0, 4)),
                'email' => $redactedEmail,
                'is_active' => false,
                'totp_secret' => null,
                'two_factor_code' => null,
                'updated_at' => now(),
            ]);

            AuditTrail::record(
                'gdpr_employee_anonymized',
                'employees',
                $id,
                beforeState: ['employee_code' => $employee->employee_code, 'employment_status' => $employee->employment_status],
                afterState: ['first_name' => 'Redacted', 'email' => $redactedEmail],
                metadata: ['gdpr_article' => 'Art. 17 Right to Erasure / Art. 89 Pseudonymisation']
            );
        });

        return redirect()->route('employees.show', $id)
            ->with('success', 'Employee personal identifiable information (PII) has been anonymized in compliance with GDPR Article 17.');
    }

    public function downloadTemplate()
    {
        abort(403, 'CSV employee import is disabled. Employee records are synchronized from HR1 and HR2.');
    }

    public function importCsv(Request $request)
    {
        return redirect()->route('employees.index')
            ->with('error', 'CSV employee import is disabled. Employee records are synchronized from HR1 and HR2.');
    }
}
