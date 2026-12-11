@extends('layouts.hims')
@section('title', 'System Administration')
@section('page-title', 'System Administration')
@section('breadcrumb', 'HIMS / Settings / System Administration')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4" style="flex-wrap:wrap;gap:12px">
    <div>
        <h2 style="font-size:20px;font-weight:700;margin:0">Settings &rarr; System Administration</h2>
        <p style="color:#6b7280;font-size:13px;margin:4px 0 0">A system administrator runs the platform, not the people in it (<code>SYS-ADMIN</code>).</p>
    </div>
    <span class="hims-badge blue"><i class="bi bi-shield-lock"></i> Gate: system.manage</span>
</div>

@if(session('success'))
    <div class="hims-alert success mb-3" data-auto-dismiss><i class="bi bi-check-circle-fill"></i> {{ session('success') }}</div>
@endif
@if(session('error'))
    <div class="hims-alert error mb-3" data-auto-dismiss><i class="bi bi-exclamation-circle-fill"></i> {{ session('error') }}</div>
@endif

@if($canAccessSystemAdministration)
<article class="hims-card mb-4 panel settings-panel" id="system-administration" style="padding:22px">
    <div class="d-flex justify-content-between align-items-center mb-3" style="flex-wrap:wrap;gap:10px">
        <div>
            <h3 style="font-size:16px;font-weight:700;margin:0">System Administration</h3>
            <span style="font-size:12.5px;color:#64748b">Platform configuration, external connections, security policies, and immutable audit logs</span>
        </div>
    </div>
    <div class="settings-resource-links d-flex gap-2" style="flex-wrap:wrap">
        <a href="{{ route('integrations.index') }}" class="btn-hims btn-hims-outline">
            <i class="bi bi-cpu"></i> Integrations ({{ $integrations->count() }} systems &amp; AI)
        </a>
        <a href="{{ route('system-connections.index') }}" class="btn-hims btn-hims-outline">
            <i class="bi bi-diagram-3"></i> System Connections (HR1 / HR2 / Payroll)
        </a>
        <a href="{{ route('audit-logs.index') }}" class="btn-hims btn-hims-outline">
            <i class="bi bi-journal-check"></i> Audit logs ({{ number_format($auditCount) }})
        </a>
        <a href="{{ route('users.index') }}" class="btn-hims btn-hims-outline">
            <i class="bi bi-people-fill"></i> Users &amp; 2FA Resets
        </a>
    </div>
</article>
@endif

<div class="row g-3 mb-4">
    {{-- 2FA Enforcement --}}
    <div class="col-lg-6">
        <div class="hims-card" style="padding:22px;height:100%">
            <h3 style="font-size:16px;font-weight:700;margin:0 0 6px"><i class="bi bi-shield-check text-primary-hims"></i> 2FA Enforcement Policy</h3>
            <p style="font-size:12.5px;color:#64748b;margin-bottom:14px">
                Email OTP 2FA is active on every login. Select privileged roles covered by heightened 2FA enforcement and optionally require Authenticator App (TOTP) retention.
            </p>
            <form method="POST" action="{{ route('settings.two-factor-enforcement.update') }}">
                @csrf
                @method('PATCH')
                <div class="mb-3" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px">
                    <div style="font-size:12px;font-weight:700;color:#0f172a;margin-bottom:8px">Enforced Roles</div>
                    @foreach(\App\Support\Roles::ALL as $roleSlug)
                        <label style="display:flex;align-items:center;gap:8px;margin-bottom:6px;font-size:13px;cursor:pointer">
                            <input type="checkbox" name="two_factor_enforced_roles[]" value="{{ $roleSlug }}"
                                @checked(in_array($roleSlug, $twoFactorEnforcedRoles, true))
                                style="width:15px;height:15px;accent-color:var(--hims-primary)">
                            <span>{{ \App\Support\Roles::label($roleSlug) }}</span>
                        </label>
                    @endforeach
                </div>
                <div class="mb-3" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px">
                    <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;margin:0">
                        <input type="hidden" name="two_factor_require_authenticator" value="0">
                        <input type="checkbox" name="two_factor_require_authenticator" value="1"
                            @checked($twoFactorRequireAuthenticator)
                            style="width:16px;height:16px;accent-color:var(--hims-primary);margin-top:2px">
                        <div>
                            <strong style="font-size:13px;color:#0f172a;display:block">Lock Authenticator App (TOTP) for Enforced Roles</strong>
                            <span style="font-size:12px;color:#64748b">Prevent enforced roles from disabling Authenticator App TOTP once configured (SysAdmin can still reset via Users &amp; Access).</span>
                        </div>
                    </label>
                </div>
                <button type="submit" class="btn-hims btn-hims-primary" style="font-size:13px;padding:8px 16px">
                    <i class="bi bi-save"></i> Save 2FA Policy
                </button>
            </form>
        </div>
    </div>

    {{-- Global Notification Emails --}}
    <div class="col-lg-6">
        <div class="hims-card" style="padding:22px;height:100%">
            <h3 style="font-size:16px;font-weight:700;margin:0 0 6px"><i class="bi bi-envelope-check text-primary-hims"></i> Notification Emails</h3>
            <p style="font-size:12.5px;color:#64748b;margin-bottom:14px">
                Global switch for outbound notification emails (credential expiry alerts and weekly supervisor digests). In-app bell notifications and 2FA security codes remain active.
            </p>
            <form method="POST" action="{{ route('settings.notification-emails.update') }}">
                @csrf
                @method('PATCH')
                <div class="mb-3" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px">
                    <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;margin:0">
                        <input type="hidden" name="notification_emails_enabled" value="0">
                        <input type="checkbox" name="notification_emails_enabled" value="1"
                            @checked($notificationEmailsEnabled)
                            style="width:16px;height:16px;accent-color:var(--hims-primary);margin-top:2px">
                        <div>
                            <strong style="font-size:13px;color:#0f172a;display:block">Enable Outbound Notification Emails</strong>
                            <span style="font-size:12px;color:#64748b">Uncheck during maintenance or staging runs to suppress non-security alert emails globally.</span>
                        </div>
                    </label>
                </div>
                <button type="submit" class="btn-hims btn-hims-primary" style="font-size:13px;padding:8px 16px">
                    <i class="bi bi-save"></i> Save Email Setting
                </button>
            </form>
        </div>
    </div>
</div>

<div class="row g-3">
    {{-- Record Access Security Gate --}}
    <div class="col-lg-6">
        <div class="hims-card" style="padding:22px;height:100%">
            <h3 style="font-size:16px;font-weight:700;margin:0 0 6px"><i class="bi bi-file-earmark-lock2-fill text-primary-hims"></i> Record Access Security Gate</h3>
            <p style="font-size:12.5px;color:#475569;margin-bottom:14px">
                Rotate the single-visit privacy curtain password required to reveal blurred employee records.
            </p>
            <form method="POST" action="{{ route('settings.record-access-password') }}">
                @csrf
                <input type="hidden" name="redirect_to" value="system-administration">
                <div class="mb-2">
                    <label class="hims-label" style="font-size:12px">Your Admin Password *</label>
                    <input type="password" name="current_admin_password" class="hims-input" placeholder="Confirm your login password" required>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-sm-6">
                        <label class="hims-label" style="font-size:12px">New Record Password *</label>
                        <input type="password" name="record_access_password" class="hims-input" minlength="8" placeholder="Min. 8 characters" required>
                    </div>
                    <div class="col-sm-6">
                        <label class="hims-label" style="font-size:12px">Confirm New Password *</label>
                        <input type="password" name="record_access_password_confirmation" class="hims-input" minlength="8" placeholder="Repeat password" required>
                    </div>
                </div>
                <button type="submit" class="btn-hims btn-hims-primary" style="font-size:13px;padding:8px 16px">
                    <i class="bi bi-shield-lock-fill"></i> Update Record Password
                </button>
            </form>
        </div>
    </div>

    {{-- AI Privacy --}}
    <div class="col-lg-6">
        <div class="hims-card" style="padding:22px;height:100%">
            <h3 style="font-size:16px;font-weight:700;margin:0 0 6px"><i class="bi bi-cpu-fill text-primary-hims"></i> AI Data-Sharing &amp; Privacy</h3>
            <p style="font-size:12.5px;color:#475569;margin-bottom:14px">
                Control whether qualitative review text and names are redacted before AI gap-analysis queries.
            </p>
            <form method="POST" action="{{ route('settings.ai-data-sharing') }}">
                @csrf
                <input type="hidden" name="redirect_to" value="system-administration">
                <div class="mb-2" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px">
                    <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;margin:0">
                        <input type="hidden" name="ai_include_comments" value="0">
                        <input type="checkbox" name="ai_include_comments" value="1" @checked($aiIncludeComments) style="width:16px;height:16px;accent-color:var(--hims-primary);margin-top:2px">
                        <div>
                            <strong style="font-size:13px;color:#0f172a;display:block">Include Qualitative Evaluation Comments</strong>
                            <span style="font-size:12px;color:#64748b">Allow strengths/improvement narratives to be included in AI gap analysis prompts.</span>
                        </div>
                    </label>
                </div>
                <div class="mb-3" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px">
                    <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;margin:0">
                        <input type="hidden" name="ai_redact_names" value="0">
                        <input type="checkbox" name="ai_redact_names" value="1" @checked($aiRedactNames) style="width:16px;height:16px;accent-color:var(--hims-primary);margin-top:2px">
                        <div>
                            <strong style="font-size:13px;color:#0f172a;display:block">Redact Staff &amp; Patient Names</strong>
                            <span style="font-size:12px;color:#64748b">Replace names with pseudonyms before sending prompts to external AI providers.</span>
                        </div>
                    </label>
                </div>
                <button type="submit" class="btn-hims btn-hims-outline" style="font-size:13px;padding:8px 16px">
                    <i class="bi bi-save"></i> Save AI Privacy Settings
                </button>
            </form>
        </div>
    </div>
</div>
@endsection
