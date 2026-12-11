<?php

use App\Http\Controllers\AdminTwoFactorController;
use App\Http\Controllers\AiController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AwardController;
use App\Http\Controllers\CompetencyController;
use App\Http\Controllers\ComplianceController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\GapAnalysisController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\LearningController;
use App\Http\Controllers\PerformanceController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RecognitionCertificateController;
use App\Http\Controllers\RecognitionController;
use App\Http\Controllers\RecordAccessController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SuccessionController;
use App\Http\Controllers\SystemAdministrationController;
use App\Http\Controllers\SystemConnectionsController;
use App\Http\Controllers\TrainingController;
use App\Http\Controllers\UserController;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

// ── Public ──────────────────────────────────────────────────
// Public landing page: the first screen before sign-in, and where an idle
// session ends up (with ?timeout=1) so the screen no longer shows any records.
Route::get('/', function () {
    return view('landing');
})->name('landing');

// Public verification for QR codes and certificate links
Route::get('/certificates/{code}', [LearningController::class, 'showCertificate'])->name('certificates.verify');

// Award certificates and badges: public so a recipient can share the link
// and anyone can confirm it is genuine (and not revoked).
Route::get('/awards/verify/{code}', [AwardController::class, 'certificate'])
    ->where('code', '[A-Za-z0-9-]+')->middleware('throttle:60,1')->name('awards.verify');
Route::get('/awards/badge/{code}.svg', [AwardController::class, 'badge'])
    ->where('code', '[A-Za-z0-9-]+')->middleware('throttle:60,1')->name('awards.badge');

/*
|--------------------------------------------------------------------------
| Authenticated routes
|--------------------------------------------------------------------------
| Every route below requires a verified login. Write operations and
| cross-employee data are further gated with the 'role' middleware
| (App\Http\Middleware\EnsureUserHasRole), which reads users.role.
|
| Roles: admin | hr_manager | training_officer | supervisor | staff | trainee
| (see App\Support\Roles for what each account type is for)
|
| The matching Gate definitions live in AppServiceProvider::registerGates()
| and are what the sidebar's @can checks use, so navigation and enforcement
| stay in step.
*/
Route::middleware(['auth', 'verified'])->group(function () {

    // Dashboard — one route, role-scoped content.
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/search', GlobalSearchController::class)->name('search');

    // ── Performance Management ───────────────────────────────
    // Not for trainees or the Training Officer (see the 'view-performance' gate).
    Route::prefix('performance')->name('performance.')->middleware('can:view-performance')->group(function () {
        Route::get('/', [PerformanceController::class, 'index'])->name('index');
        Route::get('/live-stats', [PerformanceController::class, 'liveStats'])->name('live-stats');
        Route::get('/reviews', [PerformanceController::class, 'reviewsIndex'])->name('reviews.index');

        // Opening and scoring a review is for admin, HR and department heads —
        // but holding one of those roles is only the door. Which employee you may
        // actually review is decided per-record in the controller against
        // employees.supervisor_id, so an HR account cannot review a nurse whose
        // supervisor is present and able to do it themselves; and scoring is
        // narrower still, restricted to the one account named in reviewer_id.
        //
        // The scoring screen sits inside this group rather than beside it because
        // there is now exactly one person who can use it. It is also what
        // AiActionRegistry reads to decide who may drive performance.review.status
        // from the assistant, so the role list here is load-bearing beyond the
        // routing.
        Route::middleware('role:hr_manager,supervisor')->group(function () {
            Route::get('/reviews/create', [PerformanceController::class, 'createReview'])->name('reviews.create');
            Route::post('/reviews', [PerformanceController::class, 'storeReview'])->name('reviews.store');
            Route::get('/reviews/{id}/score', [PerformanceController::class, 'scoreReview'])->name('reviews.score');
            Route::put('/reviews/{id}/score', [PerformanceController::class, 'saveScores'])->name('reviews.score.save');
            Route::post('/reviews/{id}/goals', [PerformanceController::class, 'storeGoal'])->name('reviews.goals.store');
            Route::put('/reviews/goals/{goalId}', [PerformanceController::class, 'updateGoal'])->name('reviews.goals.update');
            Route::post('/reviews/{id}/pip', [PerformanceController::class, 'storePip'])->name('reviews.pip.store');
            Route::put('/reviews/pip/{pipId}', [PerformanceController::class, 'updatePip'])->name('reviews.pip.update');
        });

        // Reading a review stays open to any signed-in account — show() answers
        // it by identity: your own review, one you wrote, or one about somebody
        // who reports to you.
        Route::post('/reviews/{id}/employee-response', [PerformanceController::class, 'storeEmployeeResponse'])
            ->name('reviews.employee-response.store');
        Route::get('/reviews/{id}', [PerformanceController::class, 'show'])->name('show');

        Route::prefix('cycles')->name('cycles.')->group(function () {
            // Cycle administration is HR Manager only (System Admins are read-only).
            Route::middleware('role:hr_manager')->group(function () {
                Route::post('/', [PerformanceController::class, 'storeCycle'])->name('store');
                Route::put('/{id}', [PerformanceController::class, 'updateCycle'])->name('update');
            });
            Route::get('/{id}', [PerformanceController::class, 'showCycle'])->name('show');
        });
        Route::post('/payroll/sync', [PerformanceController::class, 'syncPayrollRatings'])
            ->middleware('role:admin,hr_manager')
            ->name('payroll.sync');

        Route::prefix('kpis')->name('kpis.')->group(function () {
            Route::get('/', [PerformanceController::class, 'kpiIndex'])
                ->middleware('role:admin,hr_manager')
                ->name('index');
            Route::middleware('role:hr_manager')->group(function () {
                Route::post('/', [PerformanceController::class, 'kpiStore'])->name('store');
                Route::put('/{id}', [PerformanceController::class, 'kpiUpdate'])->name('update');
                Route::post('/{id}/toggle-status', [PerformanceController::class, 'kpiToggleStatus'])->name('toggle-status');
            });
        });
    });

    // ── Competency Management ────────────────────────────────
    Route::prefix('competency')->name('competency.')->group(function () {
        Route::get('/', [CompetencyController::class, 'index'])->name('index');
        Route::get('/credentials', [CompetencyController::class, 'credentialsIndex'])->name('credentials.index');

        // Integration sync & configuration belong to System Administrator.
        Route::post('/sync', [CompetencyController::class, 'syncHr'])
            ->middleware('role:admin,hr_manager')
            ->name('sync');
        Route::put('/integrations/{id}', [CompetencyController::class, 'updateIntegration'])
            ->middleware('role:admin')
            ->name('integrations.update');

        // Assessing staff and registering credentials is a supervisory/HR action.
        Route::middleware('role:hr_manager,supervisor')->group(function () {
            Route::post('/assessments', [CompetencyController::class, 'storeAssessment'])->name('assessments.store');
            Route::get('/credentials/import/template', [CompetencyController::class, 'downloadCredentialsTemplate'])->name('credentials.import.template');
            Route::post('/credentials/import', [CompetencyController::class, 'importCredentialsCsv'])->name('credentials.import');
            Route::post('/credentials', [CompetencyController::class, 'storeCredential'])->name('credentials.store');
        });

        // Framework read screen stays open to admin (read-only) and hr_manager.
        Route::get('/role-requirements', [CompetencyController::class, 'roleRequirementsIndex'])
            ->middleware('role:admin,hr_manager')
            ->name('role-requirements.index');

        // Competency framework mutations are HR Manager only.
        Route::middleware('role:hr_manager')->group(function () {
            Route::post('/domains', [CompetencyController::class, 'storeDomain'])->name('domains.store');
            Route::put('/domains/{id}', [CompetencyController::class, 'updateDomain'])->name('domains.update');
            Route::patch('/domains/{id}/toggle-status', [CompetencyController::class, 'toggleDomainStatus'])->name('domains.toggle-status');
            Route::delete('/domains/{id}', [CompetencyController::class, 'destroyDomain'])->name('domains.destroy');

            Route::post('/credentials/{id}/verify', [CompetencyController::class, 'verifyCredential'])->name('credentials.verify');
            Route::post('/role-requirements', [CompetencyController::class, 'storeRoleRequirement'])->name('role-requirements.store');
            Route::put('/role-requirements/{id}', [CompetencyController::class, 'updateRoleRequirement'])->name('role-requirements.update');
            Route::delete('/role-requirements/{id}', [CompetencyController::class, 'destroyRoleRequirement'])->name('role-requirements.destroy');
        });

        // ── AI-Driven Competency Gap Analysis (Objective 6) ──
        Route::prefix('gap-analysis')->name('gap.')->group(function () {
            // Department training-needs view: also the Training Officer.
            Route::middleware('role:admin,hr_manager,supervisor,training_officer')->group(function () {
                Route::get('/', [GapAnalysisController::class, 'index'])->name('index');
                Route::get('/department', [GapAnalysisController::class, 'department'])->name('department');
            });
            // Individual analyses quote performance reviews: supervisors and HR.
            Route::middleware('role:admin,hr_manager,supervisor')->group(function () {
                Route::get('/employee/{employeeId}', [GapAnalysisController::class, 'employee'])->name('employee');
                Route::get('/employee/{employeeId}/json', [GapAnalysisController::class, 'employeeJson'])->name('employee.json');
            });
        });

        // Wildcard last on principle: it is the only GET under /domains now
        // that the create page is a modal, but a future literal sibling added
        // above this line keeps working, and one added below would not.
        Route::get('/domains/{id}', [CompetencyController::class, 'showDomain'])->name('domains.show');
    });

    // ── Learning Management ──────────────────────────────────
    // One module with two halves, split by whose question a page answers rather
    // than by tab. The individual-facing pages (catalogue, my CPD, my pathways,
    // my renewal cycles) are open to every signed-in account. The institutional
    // pages — what the hospital requires, who is short of it, the evidence a
    // survey asks for — sit behind the two role bands at the bottom of this
    // group and used to live under a separate `compliance` prefix. They are
    // reached through the tab strip in partials/learning-tabs.blade.php, which
    // gates each tab on the same Gate as the route it points at, so a member of
    // staff is never offered a tab that would refuse them.
    Route::prefix('learning')->name('learning.')->group(function () {
        Route::get('/', [LearningController::class, 'index'])->name('index');
        Route::get('/modules', [LearningController::class, 'modulesIndex'])->name('modules.index');
        Route::get('/pathways', [LearningController::class, 'pathwaysIndex'])->name('pathways.index');
        Route::get('/cpd', [LearningController::class, 'cpdIndex'])->name('cpd.index');
        Route::get('/certificates', fn () => redirect()->route('recognition.certificates.index'))->name('certificates.index');
        Route::get('/certificates/{code}', [LearningController::class, 'showCertificate'])->name('certificates.show');

        // Authoring the catalogue is HR Manager and Training Officer only.
        Route::middleware('role:hr_manager,training_officer')->group(function () {
            Route::post('/courses', [LearningController::class, 'storeCourse'])->name('courses.store');
            Route::put('/courses/{id}', [LearningController::class, 'updateCourse'])->name('courses.update');
            Route::post('/courses/{id}/toggle-status', [LearningController::class, 'toggleCourseStatus'])->name('courses.toggle-status');
            Route::post('/pathways', [LearningController::class, 'storePathway'])->name('pathways.store');
            Route::post('/cpd/{id}/verify', [LearningController::class, 'verifyCpd'])->name('cpd.verify');

            // Re-tag an existing course against the competencies it remediates.
            Route::post('/courses/{id}/competencies', [LearningController::class, 'updateCourseCompetencies'])
                ->name('courses.competencies.update');

            // Undoing a completion withdraws evidence and its CPD credit, so it
            // is narrower than recording one.
            Route::post('/enrollments/{id}/reopen', [LearningController::class, 'reopenEnrollment'])
                ->name('enrollments.reopen');
        });

        // Recording a completion is supervisor-and-up (excluding platform admins).
        Route::post('/enrollments/{id}/complete', [LearningController::class, 'completeEnrollment'])
            ->middleware('role:hr_manager,training_officer,supervisor')
            ->name('enrollments.complete');

        Route::post('/cpd', [LearningController::class, 'storeCpd'])->name('cpd.store');

        // My own renewal cycles — visible to everyone, since the person owing
        // the hours is the one who has to earn them.
        Route::get('/my-cycles', [ComplianceController::class, 'myCycles'])->name('cycles.mine');

        // ── The institutional half (was the `compliance` prefix) ──
        Route::middleware('role:admin,hr_manager,training_officer,supervisor')->group(function () {
            Route::get('/required', [ComplianceController::class, 'index'])->name('assignments.index');
            Route::get('/renewals', [ComplianceController::class, 'atRisk'])->name('renewals.index');
            Route::get('/accreditation', [ComplianceController::class, 'accreditationReport'])->name('accreditation');
        });

        Route::post('/required', [ComplianceController::class, 'storeAssignment'])
            ->middleware('role:hr_manager,training_officer,supervisor')
            ->name('assignments.store');

        // Renewal rules & account coverage read screens stay open to admin (read-only).
        Route::middleware('role:admin,hr_manager,training_officer')->group(function () {
            Route::get('/renewals/rules', [ComplianceController::class, 'rulesIndex'])->name('renewals.rules');
            Route::get('/accounts', [ComplianceController::class, 'accountCoverage'])->name('accounts');
        });

        Route::middleware('role:hr_manager,training_officer')->group(function () {
            Route::post('/renewals/rules', [ComplianceController::class, 'storeRule'])->name('renewals.rules.store');
            Route::post('/renewals/sync', [ComplianceController::class, 'syncCycles'])->name('renewals.sync');
        });

        // Wildcards last so they cannot swallow a literal sibling above.
        Route::get('/courses/{id}', [LearningController::class, 'showCourse'])->name('courses.show');
        Route::get('/required/{id}', [ComplianceController::class, 'showAssignment'])
            ->middleware('role:admin,hr_manager,training_officer,supervisor')->name('assignments.show');
    });

    // Backward-compatible names for bookmarks, integrations, and older tests.
    Route::prefix('compliance')->name('compliance.')->group(function () {
        Route::middleware('role:admin,hr_manager,training_officer,supervisor')->group(function () {
            Route::get('/required', [ComplianceController::class, 'index'])->name('index');
            Route::get('/renewals', [ComplianceController::class, 'atRisk'])->name('at-risk');
            Route::get('/accreditation', [ComplianceController::class, 'accreditationReport'])->name('accreditation');
            Route::get('/required/{id}', [ComplianceController::class, 'showAssignment'])->name('assignments.show');
        });
        Route::post('/required', [ComplianceController::class, 'storeAssignment'])
            ->middleware('role:hr_manager,training_officer,supervisor')
            ->name('assignments.store');
        Route::middleware('role:admin,hr_manager,training_officer')->group(function () {
            Route::get('/accounts', [ComplianceController::class, 'accountCoverage'])->name('account-coverage');
            Route::get('/renewals/rules', [ComplianceController::class, 'rulesIndex'])->name('rules.index');
        });
        Route::middleware('role:hr_manager,training_officer')->group(function () {
            Route::post('/renewals/rules', [ComplianceController::class, 'storeRule'])->name('rules.store');
            Route::post('/renewals/sync', [ComplianceController::class, 'syncCycles'])->name('rules.sync');
        });
    });

    // ── Training Management ──────────────────────────────────
    Route::prefix('training')->name('training.')->group(function () {
        Route::get('/', [TrainingController::class, 'index'])->name('index');
        Route::get('/venues', [TrainingController::class, 'venuesIndex'])->name('venues.index');

        Route::middleware('role:hr_manager,training_officer,supervisor')->group(function () {
            Route::post('/sessions', [TrainingController::class, 'storeSession'])->name('sessions.store');
            Route::put('/sessions/{id}', [TrainingController::class, 'updateSession'])->name('sessions.update');
            Route::post('/sessions/{id}/reschedule', [TrainingController::class, 'rescheduleSession'])->name('sessions.reschedule');
            Route::post('/sessions/{id}/cancel', [TrainingController::class, 'cancelSession'])->name('sessions.cancel');
        });

        // Attendance: the controller allows training managers and the
        // session's own instructor (any non-admin employee) — see 'take-attendance'.
        Route::post('/sessions/{id}/checkin', [TrainingController::class, 'checkIn'])->name('sessions.checkin');

        Route::middleware('role:hr_manager,training_officer')->group(function () {
            Route::post('/venues', [TrainingController::class, 'storeVenue'])->name('venues.store');
            Route::put('/venues/{id}', [TrainingController::class, 'updateVenue'])->name('venues.update');
            Route::delete('/venues/{id}', [TrainingController::class, 'destroyVenue'])->name('venues.destroy');
        });

        Route::get('/sessions/{id}', [TrainingController::class, 'showSession'])->name('sessions.show');
        Route::post('/sessions/{id}/register', [TrainingController::class, 'register'])->name('register');
        Route::post('/sessions/{id}/feedback', [TrainingController::class, 'storeFeedback'])->name('sessions.feedback.store');
    });

    // ── Succession Planning ──────────────────────────────────
    Route::prefix('succession')->name('succession.')
        ->middleware('role:admin,hr_manager,supervisor')->group(function () {
            Route::get('/', [SuccessionController::class, 'index'])->name('index');
            Route::get('/positions', [SuccessionController::class, 'positionsIndex'])->name('positions.index');

            Route::middleware('role:hr_manager')->group(function () {
                Route::get('/positions/create', [SuccessionController::class, 'createPosition'])->name('positions.create');
                Route::post('/positions', [SuccessionController::class, 'storePosition'])->name('positions.store');
                Route::post('/positions/{id}/review', [SuccessionController::class, 'reviewPosition'])->name('positions.review');
                Route::get('/candidates/create', [SuccessionController::class, 'createCandidate'])->name('candidates.create');
                Route::post('/candidates', [SuccessionController::class, 'storeCandidate'])->name('candidates.store');
                Route::get('/candidates/{id}/edit', [SuccessionController::class, 'editCandidate'])->name('candidates.edit');
                Route::put('/candidates/{id}', [SuccessionController::class, 'updateCandidate'])->name('candidates.update');
                Route::post('/candidates/{id}/approve', [SuccessionController::class, 'approveCandidate'])->name('candidates.approve');
                Route::post('/candidates/{id}/reject', [SuccessionController::class, 'rejectCandidate'])->name('candidates.reject');
                Route::post('/candidates/{id}/promote', [SuccessionController::class, 'promoteCandidate'])->name('candidates.promote');
                Route::put('/positions/{id}/requirements', [SuccessionController::class, 'updatePositionRequirements'])->name('positions.requirements');
                Route::delete('/candidates/{id}', [SuccessionController::class, 'withdrawCandidate'])->name('candidates.withdraw');
            });

            // Development milestones: HR Managers and supervisors maintain plans;
            // System Administrators are read-only.
            Route::middleware('role:hr_manager,supervisor')->group(function () {
                Route::post('/candidates/{id}/milestones', [SuccessionController::class, 'storeMilestone'])->name('milestones.store');
                Route::put('/candidates/{id}/milestones/{pathId}', [SuccessionController::class, 'updateMilestone'])->name('milestones.update');
                Route::delete('/candidates/{id}/milestones/{pathId}', [SuccessionController::class, 'destroyMilestone'])->name('milestones.destroy');
            });

            // Wildcards last so they cannot swallow /positions/create or /candidates/create.
            Route::get('/positions/{id}', [SuccessionController::class, 'showPosition'])->name('positions.show');
            Route::get('/candidates/{id}', [SuccessionController::class, 'showCandidate'])->name('candidates.show');
        });

    // ── Employees ────────────────────────────────────────────
    // ── Development progression ──────────────────────────────
    // Deliberately outside the supervisory group below: a member of staff has
    // no directory access but must still see their own development record.
    // EmployeeController::progression() calls authorizeEmployeeAccess(), which
    // is what actually keeps staff to their own row and a supervisor to their
    // department.
    // Social Recognition is open to every authenticated role. Write paths
    // require a linked employee profile inside the controller; an account-only
    // administrator may read the wall but cannot impersonate an employee.
    Route::prefix('recognition')->name('recognition.')->group(function () {
        Route::get('/', [RecognitionController::class, 'index'])->name('index');
        Route::get('/certificates', [RecognitionCertificateController::class, 'index'])->name('certificates.index');
        Route::get('/certificates/{code}', [RecognitionCertificateController::class, 'show'])->name('certificates.show');
        Route::get('/certificates/{code}/pdf', [RecognitionCertificateController::class, 'pdf'])->name('certificates.pdf');
        Route::get('/awards', [AwardController::class, 'index'])->name('awards.index');
        Route::post('/posts', [RecognitionController::class, 'storePost'])->name('posts.store');
        Route::post('/posts/{postId}/react', [RecognitionController::class, 'react'])->name('react');
        Route::post('/posts/{postId}/comments', [RecognitionController::class, 'storeComment'])->name('comments.store');

        Route::middleware('role:hr_manager')->group(function () {
            Route::post('/certificates', [RecognitionCertificateController::class, 'store'])->name('certificates.store');
            Route::post('/certificates/{id}/revoke', [RecognitionCertificateController::class, 'revoke'])->name('certificates.revoke');
            Route::post('/badges', [RecognitionController::class, 'storeBadge'])->name('badges.store');
            Route::post('/awards/types', [AwardController::class, 'storeType'])->name('awards.types.store');
            Route::put('/awards/types/{id}', [AwardController::class, 'updateType'])->name('awards.types.update');
            Route::post('/awards/types/{id}/toggle', [AwardController::class, 'toggleType'])->name('awards.types.toggle');
            Route::post('/awards/issue', [AwardController::class, 'issue'])->name('awards.issue');
            Route::post('/awards/{awardId}/revoke', [AwardController::class, 'revoke'])->name('awards.revoke');
            Route::post('/awards/run-auto', [AwardController::class, 'runAuto'])->name('awards.run-auto');
            Route::post('/posts/{postId}/admit-points', [RecognitionController::class, 'admitPoints'])->name('posts.admit_points');
            Route::post('/posts/{postId}/reject-points', [RecognitionController::class, 'rejectPoints'])->name('posts.reject_points');
            Route::patch('/posts/{postId}/moderation', [RecognitionController::class, 'moderatePost'])->name('posts.moderate');
            Route::patch('/comments/{commentId}/moderation', [RecognitionController::class, 'moderateComment'])->name('comments.moderate');
        });
    });

    Route::get('/employees/{id}/progression', [EmployeeController::class, 'progression'])
        ->name('employees.progression')->where('id', '[0-9a-fA-F-]{36}');

    // Shortcut so the sidebar can link "My Development" without knowing the id.
    Route::get('/my-progression', [EmployeeController::class, 'myProgression'])
        ->name('employees.progression.mine');

    // Reading the directory needs a supervisory/admin/HR role; writes belong to HR Managers.
    Route::prefix('employees')->name('employees.')
        ->middleware('role:admin,hr_manager,supervisor')->group(function () {
            Route::get('/', [EmployeeController::class, 'index'])->name('index');

            Route::middleware('role:hr_manager')->group(function () {
                Route::get('/manager-setup', [EmployeeController::class, 'managerSetup'])->name('manager-setup');
                Route::get('/import/template', [EmployeeController::class, 'downloadTemplate'])->name('import.template');
                Route::post('/import', [EmployeeController::class, 'importCsv'])->name('import');
                Route::get('/create', [EmployeeController::class, 'create'])->name('create');
                Route::post('/', [EmployeeController::class, 'store'])->name('store');
                Route::get('/{id}/edit', [EmployeeController::class, 'edit'])->name('edit');
                Route::put('/{id}', [EmployeeController::class, 'update'])->name('update');
                Route::post('/{id}/anonymize', [EmployeeController::class, 'anonymize'])->name('anonymize');
                Route::delete('/{id}', [EmployeeController::class, 'destroy'])->name('destroy');
            });

            Route::get('/{id}', [EmployeeController::class, 'show'])->name('show')->where('id', '[0-9a-fA-F-]{36}');
        });

    // ── Departments ──────────────────────────────────────────
    Route::prefix('departments')->name('departments.')
        ->middleware('role:admin,hr_manager')->group(function () {
            Route::get('/', function () {
                $depts = DB::table('departments as d')
                    ->leftJoin('employees as e', 'd.department_id', '=', 'e.department_id')
                    ->leftJoin('employees as h', 'd.head_employee_id', '=', 'h.employee_id')
                    ->select('d.*',
                        DB::raw('COUNT(e.employee_id) as employee_count'),
                        DB::raw("CONCAT(COALESCE(h.first_name,''),' ',COALESCE(h.last_name,'')) as head_name"))
                    ->groupBy('d.department_id', 'd.name', 'd.department_code', 'd.head_employee_id',
                        'd.parent_dept_id', 'd.is_clinical', 'd.is_active', 'd.created_at', 'd.updated_at',
                        'h.first_name', 'h.last_name')
                    ->orderBy('d.name')->get();

                return view('departments.index', compact('depts'));
            })->name('index');

            Route::delete('/{id}', function (string $id) {
                $dept = DB::table('departments')->where('department_id', $id)->first();
                abort_if(! $dept, 404);

                $hasStaff = DB::table('employees')->where('department_id', $id)->exists();
                if ($hasStaff) {
                    return redirect()->route('departments.index')->with('error', 'Cannot delete a department with active staff. Please reassign employees first.');
                }

                DB::table('departments')->where('department_id', $id)->delete();

                return redirect()->route('departments.index')->with('success', 'Department deleted.');
            })->middleware('role:hr_manager')->name('destroy');
        });

    // ── AI ───────────────────────────────────────────────────
    // No role: middleware — the assistant is available to every signed-in user.
    // Per-user isolation is enforced inside AiController (see ownedSession()),
    // since ai_chat_messages.session_id carries no FK to scope on.
    Route::post('/ai/query', [AiController::class, 'query'])->middleware('throttle:30,1')->name('ai.query');
    Route::get('/ai/history', [AiController::class, 'history'])->name('ai.history');
    Route::delete('/ai/history', [AiController::class, 'clearHistory'])->name('ai.history.clear');

    // Chat sessions (the sidebar's conversation list).
    Route::get('/ai/sessions', [AiController::class, 'sessions'])->name('ai.sessions');
    Route::post('/ai/sessions', [AiController::class, 'storeSession'])->name('ai.sessions.store');
    Route::get('/ai/sessions/{session}/messages', [AiController::class, 'sessionMessages'])->name('ai.sessions.messages');
    Route::patch('/ai/sessions/{session}', [AiController::class, 'updateSession'])->name('ai.sessions.update');
    Route::delete('/ai/sessions/{session}', [AiController::class, 'destroySession'])->name('ai.sessions.destroy');

    // ── Notifications ─────────────────────────────────────────
    // The topbar bell is fed by a view composer (AppServiceProvider::
    // composeNotifications()), so it needs no index route — only somewhere for
    // "Mark all read" to POST to. Scoped to the caller's own employee_id inside
    // NotificationService, so one employee cannot dismiss another's alerts.
    Route::post('/notifications/read-all', function () {
        $cleared = app(NotificationService::class)
            ->markAllRead(auth()->user()->employee_id);

        return response()->json(['ok' => true, 'cleared' => $cleared]);
    })->name('notifications.read-all');

    Route::post('/notifications/{notification}/read', function (string $notification) {
        $updated = app(NotificationService::class)
            ->markRead(auth()->user()->employee_id, $notification);

        return response()->json(['ok' => true, 'updated' => $updated]);
    })->name('notifications.read');

    Route::post('/log-error', function (Request $request) {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2048'],
            'source' => ['nullable', 'string', 'max:255'],
            'lineno' => ['nullable'],
        ]);

        $message = Str::limit($validated['message'], 2048);
        $source = Str::limit($validated['source'] ?? 'unknown', 255);
        $lineno = $validated['lineno'] ?? '?';

        Log::error("JS ERROR: {$message} in {$source} on line {$lineno}", [
            'user_id' => auth()->id(),
            'ip' => $request->ip(),
        ]);

        return response()->json(['ok' => true]);
    })->middleware('throttle:5,1')->name('log-error');

    // ── Reports & Analytics (PB-18, PB-19) ───────────────────
    Route::middleware('role:admin,hr_manager,supervisor')->prefix('reports')->name('reports.')->group(function () {
        Route::get('/', [ReportController::class, 'index'])->name('index');
        Route::get('/appraisals/{id}', [ReportController::class, 'appraisalAnalytics'])->name('appraisal.show');
        Route::get('/performance', [ReportController::class, 'performanceReport'])->name('performance');
        Route::get('/performance/export', [ReportController::class, 'exportPerformanceCsv'])->name('performance.export');
        Route::get('/compliance', [ReportController::class, 'complianceReport'])->name('compliance');
        Route::get('/compliance/export', [ReportController::class, 'exportComplianceCsv'])->name('compliance.export');
    });

    // ── System Administration & User Management ───────────────
    // "A system administrator runs the platform, not the people in it."
    Route::middleware(['role:admin', 'can:system.manage'])->group(function () {
        Route::resource('users', UserController::class)->except('show');
        Route::post('/users/{id}/unlock', [UserController::class, 'unlockAccount'])->name('users.unlock');
        Route::post('/users/{id}/toggle-active', [UserController::class, 'toggleActive'])->name('users.toggle-active');
        Route::post('/users/{id}/reset-2fa', [AdminTwoFactorController::class, 'reset'])->name('users.reset-2fa');

        Route::get('/settings/system-administration', [SystemAdministrationController::class, 'index'])
            ->name('settings.system-administration');
        Route::patch('/settings/system/two-factor-enforcement', [SystemAdministrationController::class, 'updateTwoFactorEnforcementSettings'])
            ->name('settings.two-factor-enforcement.update');
        Route::patch('/settings/system/notification-emails', [SystemAdministrationController::class, 'updateNotificationEmailSettings'])
            ->name('settings.notification-emails.update');
        Route::post('/settings/ai-data-sharing', [UserController::class, 'updateAiSettings'])
            ->name('settings.ai-data-sharing');
        Route::post('/settings/record-access-password', [UserController::class, 'updateRecordAccessPassword'])
            ->name('settings.record-access-password');

        Route::prefix('integrations')->name('integrations.')->group(function () {
            Route::get('/', [IntegrationController::class, 'index'])->name('index');
            Route::patch('/ai-settings', [IntegrationController::class, 'updateAiScheduling'])->name('ai-settings.update');
            Route::post('/gemini/test', [IntegrationController::class, 'testGemini'])->name('gemini.test');
        });

        Route::prefix('system-connections')->name('system-connections.')->group(function () {
            Route::get('/', [SystemConnectionsController::class, 'index'])->name('index');
            Route::post('/hr1', [SystemConnectionsController::class, 'saveHr1'])->name('hr1.save');
            Route::post('/hr1/sync', [SystemConnectionsController::class, 'syncHr1'])->name('hr1.sync');
            Route::post('/test-hr1', [SystemConnectionsController::class, 'testHr1'])->name('hr1.test');
            Route::post('/hr2', [SystemConnectionsController::class, 'saveHr2'])->name('hr2.save');
            Route::post('/hr2/sync', [SystemConnectionsController::class, 'syncHr2'])->name('hr2.sync');
            Route::post('/hr2/sync-attendance', [SystemConnectionsController::class, 'syncHr2Attendance'])->name('hr2.sync-attendance');
            Route::post('/test-hr2', [SystemConnectionsController::class, 'testHr2'])->name('hr2.test');
            Route::post('/payroll', [SystemConnectionsController::class, 'savePayroll'])->name('payroll.save');
            Route::post('/payroll/sync', [SystemConnectionsController::class, 'syncPayroll'])->name('payroll.sync');
            Route::post('/test-payroll', [SystemConnectionsController::class, 'testPayroll'])->name('payroll.test');
            Route::post('/test-payroll-dummy', [SystemConnectionsController::class, 'sendDummyPayroll'])->name('payroll.test-dummy');
        });

        Route::get('/audit-logs/export', [AuditLogController::class, 'export'])->name('audit-logs.export');
    });

    Route::get('/audit-logs', [AuditLogController::class, 'index'])
        ->middleware('role:admin,hr_manager')
        ->name('audit-logs.index');

    Route::get('/record-access/prompt', [RecordAccessController::class, 'show'])->name('record-access.prompt');
    Route::post('/record-access/verify', [RecordAccessController::class, 'verify'])->middleware('throttle:10,1')->name('record-access.verify');
    Route::post('/record-access/unlock', [RecordAccessController::class, 'unlock'])->middleware('throttle:10,1')->name('record-access.unlock');
    Route::post('/record-access/lock', [RecordAccessController::class, 'lock'])->name('record-access.lock');
    Route::get('/audit/history', [UserController::class, 'auditHistory'])
        ->middleware('role:admin,hr_manager')->name('audit.history');
    Route::get('/audit/export', [UserController::class, 'exportAuditTrail'])
        ->middleware('role:admin,hr_manager')->name('audit.export');

    // ── Profile & GDPR Data Subject Rights ───────────────────
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/profile/export-data', [ProfileController::class, 'exportData'])->name('profile.export-data');
    Route::get('/profile/export-csv', [ProfileController::class, 'exportCsv'])->name('profile.export-csv');
    Route::post('/profile/gdpr-consent', [ProfileController::class, 'acknowledgeGdprConsent'])->name('profile.gdpr-consent');
    Route::get('/profile/totp/setup', [ProfileController::class, 'setupTotp'])->name('profile.totp.setup');
    Route::post('/profile/totp/confirm', [ProfileController::class, 'confirmTotp'])->name('profile.totp.confirm');
    Route::post('/profile/totp/disable', [ProfileController::class, 'disableTotp'])->name('profile.totp.disable');
});

// ── Public Legal & Privacy Documents ─────────────────────────
Route::get('/terms-of-service', function () {
    return view('legal.terms-of-service');
})->name('terms-of-service');

require __DIR__.'/auth.php';

// ── Automated Scheduled Tasks (Vercel Cron / External Cron) ─
//
// Authorisation: the caller must send `Authorization: Bearer <CRON_SECRET>`
// (Vercel Cron does this automatically when CRON_SECRET is set in the project)
// or `X-Cron-Key: <CRON_SECRET>` for other schedulers. The old check accepted
// the mere presence of an `x-vercel-cron` header, which any client can add, and
// a `?key=` query string, which ends up in access logs. With no secret
// configured the endpoint only answers in the local environment.
Route::get('/api/cron/{action}', function (string $action, Request $request) {
    $secret = (string) config('hims.cron_secret', '');
    $provided = (string) ($request->bearerToken() ?: $request->header('X-Cron-Key', ''));

    $authorised = $secret !== ''
        ? ($provided !== '' && hash_equals($secret, $provided))
        : app()->environment('local');

    if (! $authorised) {
        Log::warning('Rejected cron call', ['action' => $action, 'ip' => $request->ip()]);
        abort(403, 'Unauthorized cron execution.');
    }

    $commands = [
        'sync' => ['hims:sync-hr', ['--system' => 'all']],
        'scan' => ['hims:scan-credential-expiry', []],
        'prune' => ['hims:prune-expired-data', []],
        'digest' => ['hims:send-supervisor-digest', []],
    ];

    abort_unless(isset($commands[$action]), 404);

    [$command, $arguments] = $commands[$action];
    $exitCode = Artisan::call($command, $arguments);

    return response()->json([
        'status' => $exitCode === 0 ? 'success' : 'failed',
        'action' => $command,
        'output' => trim(Artisan::output()),
    ], $exitCode === 0 ? 200 : 500);
})->middleware('throttle:30,1')->name('cron.execute');
