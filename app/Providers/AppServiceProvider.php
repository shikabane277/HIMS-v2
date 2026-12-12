<?php

namespace App\Providers;

use Illuminate\Pagination\Paginator;

use App\Contracts\AiProvider;
use App\Services\Ai\AiManager;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // AiManager resolves the configured AI driver; the AiProvider contract
        // resolves to whichever provider AI_PROVIDER selects (default: gemini).
        $this->app->singleton(AiManager::class, fn ($app) => new AiManager(
            (array) $app['config']->get('services.ai', [])
        ));

        $this->app->bind(AiProvider::class, fn ($app) => $app->make(AiManager::class)->provider());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();
        if ($this->app->environment('production') || str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Guard development database against accidental destruction during test runs
        if ($this->app->environment('testing')) {
            $dbConn = (string) config('database.default');
            $dbName = (string) config("database.connections.{$dbConn}.database");
            if ($dbConn === 'mysql' && $dbName === 'hims_v2') {
                throw new \RuntimeException(
                    'SAFETY ABORT: Test suite attempted to run against development database "hims_v2". Use SQLite :memory: or a scratch database.'
                );
            }
        }

        $this->registerGates();
        $this->composeNotifications();

        Mail::extend('brevo', function (array $config) {
            $key = $config['key'] ?? config('services.brevo.key');

            return new BrevoApiTransport($key);
        });

        Password::defaults(function () {
            return $this->app->environment('testing')
                ? Password::min(8)
                : Password::min(10)->letters()->mixedCase()->numbers()->symbols();
        });
    }

    /**
     * Feed the topbar bell.
     *
     * A view composer rather than 32 controller edits: every domain screen
     * extends layouts.hims, and none of them should have to remember to pass
     * notification data down. The query is skipped entirely for guests and for
     * accounts with no linked employee profile, which is what the auth screens
     * and the seeded admin are.
     */
    private function composeNotifications(): void
    {
        View::composer('layouts.hims', function ($view) {
            $user = auth()->user();
            $employeeId = $user?->employee_id;
            $notifications = $this->app->make(NotificationService::class);

            $view->with([
                'himsNotifications' => $user ? $notifications->feedFor($user, 12) : collect(),
                'himsUnreadCount' => $notifications->unreadCount($employeeId),
            ]);
        });
    }

    /**
     * Authorisation gates for the HIMS modules.
     *
     * users.role is one of App\Support\Roles::ALL:
     * admin | hr_manager | training_officer | supervisor | staff | trainee
     * These back both route middleware and @can checks in the sidebar/views,
     * so navigation and enforcement can never drift apart.
     */
    private function registerGates(): void
    {
        Gate::before(fn ($user) => ($user instanceof \App\Models\User && $user->isSuperAdmin()) ? true : null);

        // A system administrator runs the platform, not the people in it.
        Gate::define('system.manage', fn ($user) => $user->isAdmin());

        // Account administration (platform operator only).
        Gate::define('manage-users', fn ($user) => $user->isAdmin());

        // Organisation & employee records: HR owns the master data;
        // System Administrator and supervisors hold read-only visibility.
        Gate::define('manage-departments', fn ($user) => $user->hasRole('hr_manager'));
        Gate::define('view-departments', fn ($user) => $user->hasRole('admin', 'hr_manager'));
        Gate::define('manage-employees', fn ($user) => $user->hasRole('hr_manager'));
        Gate::define('view-employees', fn ($user) => $user->hasRole('admin', 'hr_manager', 'supervisor'));

        // Performance: HR Managers and department heads run reviews for staff.
        // System Administrators have org-wide read-only visibility, blocked from workforce writes.
        Gate::define('manage-performance', fn ($user) => $user->hasRole('hr_manager', 'supervisor'));
        Gate::define('view-performance', fn ($user) => ! $user->isTrainee() && ! $user->isTrainingOfficer());
        Gate::define('manage-review-cycles', fn ($user) => $user->hasRole('hr_manager'));

        // Competency assessment, credential verification, and framework authoring.
        Gate::define('manage-competency', fn ($user) => $user->hasRole('hr_manager', 'supervisor'));
        Gate::define('manage-competency-framework', fn ($user) => $user->hasRole('hr_manager'));

        // Course/pathway authoring and training scheduling.
        // HR Managers and Training Officers own the learning programme hospital-wide.
        Gate::define('manage-learning', fn ($user) => $user->hasRole('hr_manager', 'training_officer'));
        Gate::define('manage-training', fn ($user) => $user->hasRole('hr_manager', 'training_officer', 'supervisor'));

        // Attendance: training managers, or the instructor of that session
        // (any non-admin employee — a staff nurse teaching BLS marks her own class).
        Gate::define('take-attendance', fn ($user, $session) => $user->can('manage-training')
            || (! $user->isAdmin() && $user->employee_id && $session && $session->instructor_id === $user->employee_id));

        Gate::define('manage-venues', fn ($user) => $user->hasRole('hr_manager', 'training_officer'));
        Gate::define('record-completion', fn ($user) => $user->hasRole('hr_manager', 'training_officer', 'supervisor'));

        // Compliance oversight: System Admin & supervisors read; HR/Training Officers manage policy.
        Gate::define('view-compliance', fn ($user) => $user->hasRole('admin', 'hr_manager', 'training_officer', 'supervisor'));
        Gate::define('manage-compliance', fn ($user) => $user->hasRole('hr_manager', 'training_officer'));

        // Succession planning: HR manages; System Admin and supervisors read.
        Gate::define('manage-succession', fn ($user) => $user->hasRole('hr_manager'));
        Gate::define('view-succession', fn ($user) => $user->hasRole('admin', 'hr_manager', 'supervisor'));

        // Social recognition governance and moderation belong to HR Managers.
        Gate::define('manage-recognition', fn ($user) => $user->hasRole('hr_manager'));

        // Compliance & security visibility: System Admin + HR read audit history.
        Gate::define('view-audit-history', fn ($user) => $user->hasRole('admin', 'hr_manager'));

        // Organisation-wide analytics vs. own-department analytics (read-only).
        Gate::define('view-org-analytics', fn ($user) => $user->hasRole('admin', 'hr_manager'));

        // The AI gap analysis reads across employee performance data.
        Gate::define('run-gap-analysis', fn ($user) => $user->hasRole('admin', 'hr_manager', 'supervisor'));

        // Department-level training needs (no individual performance data) —
        // also open to the Training Officer.
        Gate::define('view-training-needs', fn ($user) => $user->hasRole('admin', 'hr_manager', 'supervisor', 'training_officer'));

        // Reports & Analytics hub (performance-heavy) — not for self-service
        // accounts or the Training Officer, who has the accreditation report.
        Gate::define('view-reports', fn ($user) => $user->hasRole('admin', 'hr_manager', 'supervisor'));
    }
}
