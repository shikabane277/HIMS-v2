<?php

namespace App\Http\Controllers;

use App\Support\AuditTrail;
use App\Support\Roles;
use App\Support\SystemSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class SystemAdministrationController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $twoFactorEnforcedRoles = SystemSettings::twoFactorEnforcedRoles();
        $twoFactorRequireAuthenticator = SystemSettings::twoFactorRequireAuthenticator();
        $notificationEmailsEnabled = SystemSettings::notificationEmailsEnabled();
        $aiIncludeComments = SystemSettings::aiIncludeComments();
        $aiRedactNames = SystemSettings::aiRedactNames();

        $integrations = Schema::hasTable('system_integrations')
            ? DB::table('system_integrations')->orderBy('system_code')->get()
            : collect();

        $auditCount = Schema::hasTable('audit_trails')
            ? DB::table('audit_trails')->count()
            : 0;

        $canAccessSystemAdministration = true;

        return view('admin.settings', compact(
            'twoFactorEnforcedRoles',
            'twoFactorRequireAuthenticator',
            'notificationEmailsEnabled',
            'aiIncludeComments',
            'aiRedactNames',
            'integrations',
            'auditCount',
            'canAccessSystemAdministration'
        ));
    }

    public function updateTwoFactorEnforcementSettings(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $validated = $request->validate([
            'two_factor_enforced_roles' => ['nullable', 'array'],
            'two_factor_enforced_roles.*' => ['string', Rule::in(Roles::ALL)],
            'two_factor_require_authenticator' => ['nullable', 'boolean'],
        ]);

        $roles = array_values(array_unique(array_map(
            fn ($r) => Roles::normalize((string) $r) ?? '',
            $validated['two_factor_enforced_roles'] ?? []
        )));

        $requireTotp = $request->boolean('two_factor_require_authenticator');

        SystemSettings::set(SystemSettings::KEY_TWO_FACTOR_ENFORCED_ROLES, json_encode($roles));
        SystemSettings::set(SystemSettings::KEY_TWO_FACTOR_REQUIRE_AUTHENTICATOR, $requireTotp ? '1' : '0');

        AuditTrail::record('two_factor_enforcement_updated', 'system_settings', SystemSettings::KEY_TWO_FACTOR_ENFORCED_ROLES, afterState: [
            'enforced_roles' => $roles,
            'require_authenticator' => $requireTotp,
        ]);

        return back()->with('success', 'Two-factor enforcement policy updated.');
    }

    public function updateNotificationEmailSettings(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $enabled = $request->boolean('notification_emails_enabled');
        SystemSettings::set(SystemSettings::KEY_NOTIFICATION_EMAILS_ENABLED, $enabled ? '1' : '0');

        AuditTrail::record('notification_email_settings_updated', 'system_settings', SystemSettings::KEY_NOTIFICATION_EMAILS_ENABLED, afterState: [
            'notification_emails_enabled' => $enabled,
        ]);

        return back()->with('success', $enabled
            ? 'Global notification emails enabled.'
            : 'Global notification emails disabled.');
    }
}
