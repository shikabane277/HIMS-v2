@extends('layouts.hims')
@section('title','User Management')
@section('page-title','User Management')
@section('breadcrumb','HIMS / Admin / Users')
@section('content')

<style>
    @keyframes livePulse {
        0% { transform: scale(0.9); opacity: 0.7; }
        50% { transform: scale(1.2); opacity: 1; }
        100% { transform: scale(0.9); opacity: 0.7; }
    }
    .live-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        background: #10b981;
        display: inline-block;
        animation: livePulse 2s infinite ease-in-out;
    }
    @keyframes rowHighlight {
        0% { background-color: #dcfce7 !important; }
        100% { background-color: transparent !important; }
    }
    .row-newly-added {
        animation: rowHighlight 3s ease-out forwards;
    }
    .live-status-pill {
        font-size: 11.5px;
        color: #059669;
        background: #ecfdf5;
        border: 1px solid #a7f3d0;
        padding: 3px 8px;
        border-radius: 9999px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-weight: 500;
        margin-left: 8px;
    }
</style>

<div class="d-flex justify-content-between align-items-center mb-4" style="flex-wrap:wrap;gap:12px">
    <div>
        <h2 style="font-size:20px;font-weight:700;margin:0;display:flex;align-items:center">
            System Users
            <span class="live-status-pill" id="liveSyncBadge" title="This page automatically reflects newly created accounts in real time">
                <span class="live-dot"></span> Live Sync Active
            </span>
        </h2>
        <p style="color:#6b7280;font-size:13px;margin:4px 0 0">Manage login accounts that can access HIMS. New accounts appear immediately.</p>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn-hims btn-hims-primary" data-modal-open="userCreateModal"><i class="bi bi-person-plus-fill"></i> Add User</button>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-sm-3">
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-people"></i></div>
            <div class="stat-value" id="stat-total-users">{{ $total }}</div>
            <div class="stat-label">Total Users</div>
        </div>
    </div>
    <div class="col-sm-3">
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-shield-check"></i></div>
            <div class="stat-value" id="stat-admin-users">{{ $users->where('role','admin')->count() }}</div>
            <div class="stat-label">Admins</div>
        </div>
    </div>
    <div class="col-sm-3">
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-briefcase"></i></div>
            <div class="stat-value" id="stat-manager-users">{{ $users->whereIn('role',['hr_manager','supervisor'])->count() }}</div>
            <div class="stat-label">Managers</div>
        </div>
    </div>
    <div class="col-sm-3">
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-lock"></i></div>
            <div class="stat-value" id="stat-locked-users">{{ $users->filter(fn($u) => isset($u->locked_until) && $u->locked_until && now()->lt($u->locked_until))->count() }}</div>
            <div class="stat-label">Locked Accounts</div>
        </div>
    </div>
</div>

{{-- Account types & what each can do (App\Support\Roles) --}}
<details class="hims-card mb-3" style="padding:12px 18px">
    <summary style="cursor:pointer;font-weight:700;font-size:14px"><i class="bi bi-diagram-3"></i> Account types &amp; permissions</summary>
    <p style="font-size:12.5px;color:#6b7280;margin:8px 0 12px">Accounts and employee details come from HR1/HR2; choose the account type here. Anyone named as a training session's instructor can take attendance for that session, whatever their account type.</p>
    <div class="row g-3">
        @foreach(\App\Support\Roles::definitions() as $key => $def)
        <div class="col-md-6 col-xl-4">
            <div style="border:1px solid var(--hims-border);border-radius:10px;padding:12px;height:100%">
                <div style="font-weight:700"><i class="bi {{ $def['icon'] }}" style="color:var(--hims-primary)"></i> {{ $def['label'] }}
                    <span class="hims-badge gray" style="font-weight:500">{{ (int) ($roleCounts[$key] ?? 0) }}</span></div>
                <div style="font-size:12px;color:#6b7280;margin:2px 0 6px">{{ $def['who'] }} <strong>Scope:</strong> {{ $def['scope'] }}.</div>
                <ul style="margin:0 0 4px;padding-left:18px;font-size:12px">
                    @foreach($def['can'] as $item)<li>{{ $item }}</li>@endforeach
                </ul>
                <ul style="margin:0;padding-left:18px;font-size:12px;color:#991b1b;list-style:'✕  '">
                    @foreach($def['cannot'] as $item)<li>{{ $item }}</li>@endforeach
                </ul>
            </div>
        </div>
        @endforeach
    </div>
</details>

{{-- Filters Toolbar --}}
<div class="hims-card mb-3" style="padding:12px 18px">
    <form method="GET" action="{{ route('users.index') }}" class="row g-2 align-items-center" id="usersFilterForm">
        <div class="col-md-5">
            <div style="position:relative">
                <i class="bi bi-search" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:#9ca3af;font-size:14px"></i>
                <input type="text" name="search" id="userSearchInput" class="hims-input" style="padding-left:36px;height:38px"
                       placeholder="Search by name or email..." value="{{ request('search') }}" autocomplete="off">
            </div>
        </div>
        <div class="col-md-3">
            <select name="role" id="userRoleFilter" class="hims-input hims-select" style="height:38px">
                <option value="">All Roles</option>
                @foreach(\App\Support\Roles::options() as $value => $label)
                <option value="{{ $value }}" @selected(request('role') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <select name="sort" id="userSortFilter" class="hims-input hims-select" style="height:38px">
                <option value="latest" @selected(request('sort', 'latest') === 'latest')>Newest First</option>
                <option value="name" @selected(request('sort') === 'name')>Name (A-Z)</option>
            </select>
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button type="submit" class="btn-hims btn-hims-outline btn-sm" style="height:38px;flex:1"><i class="bi bi-funnel"></i> Filter</button>
            @if(request()->hasAny(['search', 'role', 'sort']))
                <a href="{{ route('users.index') }}" class="btn-hims btn-hims-ghost btn-sm" style="height:38px;padding:8px" title="Reset Filters"><i class="bi bi-x-circle"></i></a>
            @endif
        </div>
    </form>
</div>

<div id="liveUserAlert" class="hims-alert success mb-3" style="display:none">
    <i class="bi bi-check-circle-fill"></i> <span id="liveUserAlertMsg"></span>
</div>

<div class="hims-card">
    <div class="hims-sensitive-wrapper">
        <div class="hims-sensitive-records {{ ! \App\Support\RecordAccess::isUnlocked() ? 'is-blurred' : '' }}">
            <div class="card-body" style="padding:0">
                <table class="hims-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>Admin System</th>
                            <th>Linked Employee</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="usersTableBody">
                        @include('users._table_rows', ['users' => $users])
                    </tbody>
                </table>
            </div>
        </div>
        @if(! \App\Support\RecordAccess::isUnlocked())
            @include('partials.record-access-overlay', ['slot' => 'Hospital user accounts and linked employee identities are protected. Enter the Record Access Password to unblur.'])
        @endif
    </div>
    <div id="usersPaginationContainer" style="{{ $users->hasPages() ? '' : 'display:none;' }}padding:16px 22px;border-top:1px solid var(--hims-border)">
        {{ $users->links() }}
    </div>
</div>

{{-- System Administration Resource Links --}}
@can('system.manage')
<article class="hims-card mb-4 panel settings-panel" id="system-administration" style="padding:18px 22px">
    <div class="d-flex justify-content-between align-items-center" style="flex-wrap:wrap;gap:12px">
        <div>
            <h3 style="font-size:15px;font-weight:700;margin:0"><i class="bi bi-sliders text-primary-hims"></i> System Administration</h3>
            <span style="font-size:12px;color:#64748b">Platform settings, external connections, AI integrations, and audit logs</span>
        </div>
        <div class="settings-resource-links d-flex gap-2" style="flex-wrap:wrap">
            <a href="{{ route('settings.system-administration') }}" class="btn-hims btn-hims-outline btn-sm">System Settings</a>
            <a href="{{ route('integrations.index') }}" class="btn-hims btn-hims-outline btn-sm">Integrations</a>
            <a href="{{ route('system-connections.index') }}" class="btn-hims btn-hims-outline btn-sm">System Connections</a>
            <a href="{{ route('audit-logs.index') }}" class="btn-hims btn-hims-outline btn-sm">Audit logs</a>
        </div>
    </div>
</article>
@endcan

{{-- System Security & Privacy Settings --}}
<div class="row g-3 mb-4">
    {{-- Record Access Password Card --}}
    <div class="col-lg-6">
        <div class="hims-card" style="padding:22px;height:100%">
            <div class="d-flex align-items-center gap-2 mb-2">
                <div style="width:36px;height:36px;border-radius:8px;background:linear-gradient(135deg,#0d9488,#0284c7);color:#fff;display:inline-flex;align-items:center;justify-content:center;font-size:18px">
                    <i class="bi bi-file-earmark-lock2-fill"></i>
                </div>
                <div>
                    <h3 style="font-size:16px;font-weight:700;margin:0">Record Access Security Gate</h3>
                    <span style="font-size:12px;color:#64748b">Single-visit password required to view employee records</span>
                </div>
            </div>

            <p style="font-size:12.5px;color:#475569;line-height:1.5;margin-bottom:16px">
                For clinical terminal safety, staff viewing employee performance, credentials, and workforce records must authorize each visit using this administrator-set password.
            </p>

            <form method="POST" action="{{ route('settings.record-access-password') }}">
                @csrf
                <div class="mb-2">
                    <label class="hims-label" style="font-size:12px">Your Admin Password *</label>
                    <input type="password" name="current_admin_password" class="hims-input" placeholder="Confirm your login password" required style="font-size:13px">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-sm-6">
                        <label class="hims-label" style="font-size:12px">New Record Password *</label>
                        <input type="password" name="record_access_password" class="hims-input" minlength="8" placeholder="Min. 8 characters" required style="font-size:13px">
                    </div>
                    <div class="col-sm-6">
                        <label class="hims-label" style="font-size:12px">Confirm New Password *</label>
                        <input type="password" name="record_access_password_confirmation" class="hims-input" minlength="8" placeholder="Repeat password" required style="font-size:13px">
                    </div>
                </div>
                <button type="submit" class="btn-hims btn-hims-primary" style="font-size:13px;padding:8px 16px">
                    <i class="bi bi-shield-lock-fill"></i> Update Record Password
                </button>
            </form>
        </div>
    </div>

    {{-- AI Privacy Settings Card --}}
    <div class="col-lg-6">
        <div class="hims-card" style="padding:22px;height:100%">
            <div class="d-flex align-items-center gap-2 mb-2">
                <div style="width:36px;height:36px;border-radius:8px;background:linear-gradient(135deg,#6366f1,#8b5cf6);color:#fff;display:inline-flex;align-items:center;justify-content:center;font-size:18px">
                    <i class="bi bi-robot"></i>
                </div>
                <div>
                    <h3 style="font-size:16px;font-weight:700;margin:0">AI Privacy & Data Sharing</h3>
                    <span style="font-size:12px;color:#64748b">Control workforce privacy with external AI models</span>
                </div>
            </div>

            <p style="font-size:12.5px;color:#475569;line-height:1.5;margin-bottom:16px">
                Configure data redaction when generating automated review feedback or AI summaries. Patient and clinical privacy are strictly enforced.
            </p>

            <form method="POST" action="{{ route('settings.ai-data-sharing') }}">
                @csrf
                <div class="mb-3" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px">
                    <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;margin:0">
                        <input type="hidden" name="ai_include_comments" value="0">
                        <input type="checkbox" name="ai_include_comments" value="1" {{ !empty($aiIncludeComments) ? 'checked' : '' }} style="width:16px;height:16px;accent-color:var(--hims-primary);margin-top:2px">
                        <div>
                            <strong style="font-size:13px;color:#0f172a;display:block">Share Review Feedback Comments</strong>
                            <span style="font-size:12px;color:#64748b">Allow narrative evaluator comments to be processed by AI model for summaries.</span>
                        </div>
                    </label>
                </div>

                <div class="mb-3" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px">
                    <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;margin:0">
                        <input type="hidden" name="ai_redact_names" value="0">
                        <input type="checkbox" name="ai_redact_names" value="1" {{ !empty($aiRedactNames) ? 'checked' : '' }} style="width:16px;height:16px;accent-color:var(--hims-primary);margin-top:2px">
                        <div>
                            <strong style="font-size:13px;color:#0f172a;display:block">Redact Staff & Patient Names</strong>
                            <span style="font-size:12px;color:#64748b">Replace employee and patient names with pseudonyms before sending to AI (Recommended).</span>
                        </div>
                    </label>
                </div>

                <button type="submit" class="btn-hims btn-hims-ghost" style="font-size:13px;padding:8px 16px;border:1px solid var(--hims-border)">
                    <i class="bi bi-save"></i> Save AI Privacy Settings
                </button>
            </form>
        </div>
    </div>
</div>

@push('modals')
{{-- Create User Modal --}}
<div class="hims-modal-backdrop" id="userCreateModal" role="dialog" aria-modal="true" aria-labelledby="userCreateModalTitle">
    <div class="hims-modal" style="max-width:580px">
        <div class="hims-modal-header">
            <h4 id="userCreateModalTitle"><i class="bi bi-person-plus-fill"></i> Add System User</h4>
            <button type="button" class="hims-modal-close" data-modal-dismiss aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="{{ route('users.store') }}" id="ajaxUserCreateForm">
            @csrf
            <div class="hims-modal-body">
                <div id="userCreateError" class="hims-alert error mb-3" style="display:none"></div>

                <div class="row g-3">
                    <div class="col-12">
                        <label class="hims-label">Full Name *</label>
                        <input type="text" name="name" class="hims-input" required placeholder="e.g. Maria Santos">
                    </div>
                    <div class="col-12">
                        <label class="hims-label">Email Address *</label>
                        <input type="email" name="email" class="hims-input" required placeholder="user@hospital.com">
                    </div>
                    <div class="col-md-6">
                        <label class="hims-label">Password *</label>
                        <input type="password" name="password" class="hims-input" required minlength="8" placeholder="Min. 8 characters">
                    </div>
                    <div class="col-md-6">
                        <label class="hims-label">Confirm Password *</label>
                        <input type="password" name="password_confirmation" class="hims-input" required minlength="8" placeholder="Repeat password">
                    </div>
                    <div class="col-md-6">
                        <label class="hims-label">Role *</label>
<select name="role" class="hims-input hims-select" required onchange="var t=this.form.querySelector('[data-access-end]'); if (t) { t.style.display = this.value === 'trainee' ? '' : 'none'; t.querySelector('input').required = this.value === 'trainee'; }">
                            @foreach(\App\Support\Roles::options() as $value => $label)
                                <option value="{{ $value }}" @selected('staff' === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6" data-access-end style="display:none">
                        <label class="hims-label">Access end date <span style="color:#9ca3af;font-weight:400">(required for trainees)</span></label>
                        <input type="date" name="access_expires_at" class="hims-input" min="{{ now()->addDay()->toDateString() }}" value="" >
                        <div style="font-size:11px;color:#6b7280">Last day of the placement / orientation. Sign-in stops after this date.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="hims-label">Link to Employee <span style="color:#9ca3af;font-weight:400">(optional)</span></label>
                        <select name="employee_id" class="hims-input hims-select" id="modalEmployeeSelect">
                            <option value="">— Not linked —</option>
                            @foreach($employees as $emp)
                                <option value="{{ $emp->employee_id }}">{{ $emp->first_name }} {{ $emp->last_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12" style="background:var(--hims-primary-pale);border-radius:8px;padding:10px 12px;font-size:12px;color:#6b7280;border:1px solid var(--hims-border)">
                        <strong style="color:var(--hims-primary)">Account types:</strong>
                        @foreach(\App\Support\Roles::definitions() as $def)
                            <div style="margin-top:4px"><span class="badge bg-white text-dark border me-1"><i class="bi {{ $def['icon'] }}"></i> {{ $def['label'] }}</span> {{ $def['scope'] }} — {{ $def['who'] }}</div>
                        @endforeach
                    </div>
                </div>
            </div>
            <div class="hims-modal-footer">
                <button type="button" class="btn-hims btn-hims-ghost" data-modal-dismiss>Cancel</button>
                <button type="submit" class="btn-hims btn-hims-primary" id="btnSubmitCreateUser">
                    <i class="bi bi-check-circle"></i> Create User
                </button>
            </div>
        </form>
    </div>
</div>

{{-- Unlock Modals --}}
@foreach($users as $user)
@if(isset($user->locked_until) && $user->locked_until && now()->lt($user->locked_until))
<div class="hims-modal-backdrop" id="unlockModal-{{ $user->id }}" style="display:none">
    <div class="hims-modal" style="max-width:460px">
        <div class="hims-modal-header">
            <h4><i class="bi bi-unlock"></i> Unlock Account</h4>
            <button type="button" class="hims-modal-close" data-modal-dismiss>&times;</button>
        </div>
        <form method="POST" action="{{ route('users.unlock', $user->id) }}">
            @csrf
            <div class="hims-modal-body">
                <div class="mb-3">
                    <label class="hims-label">User Account</label>
                    <input type="text" class="hims-input" value="{{ $user->name }} ({{ $user->email }})" readonly>
                </div>
                <div class="mb-3">
                    <label class="hims-label">Failed Login Attempts</label>
                    <input type="text" class="hims-input" value="{{ $user->failed_login_attempts ?? 5 }}" readonly>
                </div>
                <div class="mb-3">
                    <label class="hims-label">Locked Until</label>
                    <input type="text" class="hims-input" value="{{ $user->locked_until }}" readonly>
                </div>
            </div>
            <div class="hims-modal-footer">
                <button type="button" class="btn-hims btn-hims-ghost" data-modal-dismiss>Cancel</button>
                <button type="submit" class="btn-hims btn-hims-primary">Unlock Now</button>
            </div>
        </form>
    </div>
</div>
@endif

{{-- Reset 2FA Modal --}}
<div class="hims-modal-backdrop" id="reset2faModal-{{ $user->id }}" style="display:none">
    <div class="hims-modal" style="max-width:460px">
        <div class="hims-modal-header">
            <h4><i class="bi bi-shield-exclamation"></i> Reset User 2FA</h4>
            <button type="button" class="hims-modal-close" data-modal-dismiss>&times;</button>
        </div>
        <form method="POST" action="{{ route('users.reset-2fa', $user->id) }}">
            @csrf
            <div class="hims-modal-body">
                <p style="font-size:12.5px;color:#64748b;margin-bottom:12px">
                    Clears TOTP authenticator secret, pending OTP codes, and trusted devices for <strong>{{ $user->name }}</strong> ({{ $user->email }}).
                </p>
                <div class="mb-2">
                    <label class="hims-label">Confirm Your Admin Password *</label>
                    <input type="password" name="current_admin_password" class="hims-input" required placeholder="Enter your admin password">
                </div>
            </div>
            <div class="hims-modal-footer">
                <button type="button" class="btn-hims btn-hims-ghost" data-modal-dismiss>Cancel</button>
                <button type="submit" class="btn-hims btn-hims-primary">Reset 2FA</button>
            </div>
        </form>
    </div>
</div>
@endforeach
@endpush

@include('partials.modal-js')

@push('scripts')
<script>
(() => {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const createForm = document.getElementById('ajaxUserCreateForm');
    const submitBtn = document.getElementById('btnSubmitCreateUser');
    const errorBox = document.getElementById('userCreateError');
    const tableBody = document.getElementById('usersTableBody');
    const paginationContainer = document.getElementById('usersPaginationContainer');
    const liveAlert = document.getElementById('liveUserAlert');
    const liveAlertMsg = document.getElementById('liveUserAlertMsg');

    // ── 1. In-Page AJAX User Creation ──────────────────────────────
    if (createForm) {
        createForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (submitBtn.disabled) return;

            errorBox.style.display = 'none';
            errorBox.textContent = '';
            submitBtn.disabled = true;
            const originalHtml = submitBtn.innerHTML;
            submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true" style="width:0.9rem;height:0.9rem;border-width:2px;"></span> Creating...';

            try {
                const formData = new FormData(createForm);
                const res = await fetch(createForm.action, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: formData
                });

                let data = null;
                try {
                    data = await res.json();
                } catch (_) {
                    data = null;
                }

                if (!res.ok) {
                    const msg = data?.message || Object.values(data?.errors || {})[0]?.[0] || (res.status === 419 ? 'Session expired. Please refresh the page.' : `Unable to create user (Status ${res.status}).`);
                    errorBox.textContent = msg;
                    errorBox.style.display = 'block';
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalHtml;
                    return;
                }

                // Success: Close modal & reset form
                if (window.himsModal && window.himsModal.close) {
                    window.himsModal.close('userCreateModal');
                }
                createForm.reset();

                // Show success banner
                if (liveAlert && liveAlertMsg) {
                    liveAlertMsg.textContent = data?.message || 'User created successfully.';
                    liveAlert.style.display = 'flex';
                    setTimeout(() => { liveAlert.style.display = 'none'; }, 5000);
                }

                // Immediately pull updated rows & highlight the new row
                await refreshUsersTable(true);

            } catch (err) {
                errorBox.textContent = err?.message || 'A connection error occurred. Please try again.';
                errorBox.style.display = 'block';
            } finally {
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalHtml;
            }
        });
    }

    // ── 2. Dynamic Live Sync Table Refresh ─────────────────────────
    let isFetching = false;
    async function refreshUsersTable(highlightFirst = false) {
        if (isFetching) return;
        isFetching = true;

        try {
            const form = document.getElementById('usersFilterForm');
            const url = new URL(form ? form.action : window.location.href);

            if (form) {
                const formData = new FormData(form);
                for (const [k, v] of formData.entries()) {
                    if (v) url.searchParams.set(k, v);
                    else url.searchParams.delete(k);
                }
            }

            const res = await fetch(url.toString(), {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });

            if (!res.ok) return;
            const data = await res.json();

            if (data.html && tableBody) {
                tableBody.innerHTML = data.html;

                if (highlightFirst) {
                    const firstRow = tableBody.querySelector('tr');
                    if (firstRow) {
                        firstRow.classList.add('row-newly-added');
                        setTimeout(() => firstRow.classList.remove('row-newly-added'), 3500);
                    }
                }
            }

            if (data.pagination_html !== undefined && paginationContainer) {
                paginationContainer.innerHTML = data.pagination_html;
                paginationContainer.style.display = data.pagination_html ? '' : 'none';
            }

            if (data.stats) {
                const totalEl = document.getElementById('stat-total-users');
                const adminEl = document.getElementById('stat-admin-users');
                const managerEl = document.getElementById('stat-manager-users');
                const lockedEl = document.getElementById('stat-locked-users');

                if (totalEl) totalEl.textContent = data.stats.total;
                if (adminEl) adminEl.textContent = data.stats.admins;
                if (managerEl) managerEl.textContent = data.stats.managers;
                if (lockedEl) lockedEl.textContent = data.stats.locked;
            }

        } catch (e) {
            // Silently ignore transient network drops during background sync
        } finally {
            isFetching = false;
        }
    }

    // Expose for external calls
    window.refreshUsersTable = refreshUsersTable;

    // ── 3. Background Sync Triggers ────────────────────────────────
    // (a) Periodic sync every 10 seconds
    setInterval(() => {
        if (!document.hidden) refreshUsersTable(false);
    }, 10000);

    // (b) Immediate sync when tab regains focus or visibility
    window.addEventListener('focus', () => refreshUsersTable(false));
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshUsersTable(false);
    });

    // (c) Sync when AI assistant or background action mutates data
    window.addEventListener('hims:data-mutated', () => refreshUsersTable(true));

    // (d) Live Filter inputs debounce
    const searchInput = document.getElementById('userSearchInput');
    const roleSelect = document.getElementById('userRoleFilter');
    const sortSelect = document.getElementById('userSortFilter');

    let searchTimer = null;
    if (searchInput) {
        searchInput.addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => refreshUsersTable(false), 300);
        });
    }
    if (roleSelect) {
        roleSelect.addEventListener('change', () => refreshUsersTable(false));
    }
    if (sortSelect) {
        sortSelect.addEventListener('change', () => refreshUsersTable(false));
    }
})();
</script>
@endpush
@endsection
