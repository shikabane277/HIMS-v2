@extends('layouts.hims')
@section('title', 'System Connections')
@section('page-title', 'System Connections')
@section('breadcrumb', 'HIMS / System Administration / System Connections')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4" style="flex-wrap:wrap;gap:12px">
    <div>
        <h2 style="font-size:20px;font-weight:700;margin:0">System Connections (HR1, HR2 &amp; Payroll)</h2>
        <p style="color:#6b7280;font-size:13px;margin:4px 0 0">Configure encrypted external API endpoints, test connectivity, and run manual synchronizations.</p>
    </div>
    <a href="{{ route('settings.system-administration') }}" class="btn-hims btn-hims-ghost"><i class="bi bi-arrow-left"></i> System Administration</a>
</div>

@if(session('success'))
    <div class="hims-alert success mb-3" data-auto-dismiss><i class="bi bi-check-circle-fill"></i> {{ session('success') }}</div>
@endif
@if(session('error'))
    <div class="hims-alert error mb-3" data-auto-dismiss><i class="bi bi-exclamation-circle-fill"></i> {{ session('error') }}</div>
@endif
@if($errors->any())
    <div class="hims-alert error mb-3"><i class="bi bi-exclamation-circle-fill"></i> {{ $errors->first() }}</div>
@endif

<div class="row g-3">
    {{-- HR1 --}}
    <div class="col-lg-4">
        <div class="hims-card" style="padding:20px;height:100%">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <h3 style="font-size:16px;font-weight:700;margin:0">HR1 (Core HR &amp; Credentials)</h3>
                <span class="hims-badge {{ ($hr1['last_sync_status'] ?? 'idle') === 'success' ? 'green' : (($hr1['last_sync_status'] ?? 'idle') === 'error' ? 'red' : 'gray') }}">
                    {{ ucfirst($hr1['last_sync_status'] ?? 'idle') }}
                </span>
            </div>
            <p style="font-size:12px;color:#64748b;margin-bottom:12px">{{ $hr1['last_sync_message'] ?? 'Pulls employee licenses and PRC credentials.' }}</p>
            <form method="POST" action="{{ route('system-connections.hr1.save') }}">
                @csrf
                <div class="mb-2">
                    <label class="hims-label" style="font-size:12px">Base URL (HTTPS)</label>
                    <input type="url" name="base_url" class="hims-input" value="{{ old('base_url', $hr1['base_url'] ?? '') }}" placeholder="https://hr1.djnrmhs.com/api/v1">
                </div>
                <div class="mb-2">
                    <label class="hims-label" style="font-size:12px">Bearer Token / API Key</label>
                    <input type="password" name="api_key" class="hims-input" placeholder="{{ !empty($hr1['api_key']) ? '••••••••'.substr($hr1['api_key'], -4).' (leave blank to keep)' : 'Enter token' }}">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="hims-label" style="font-size:12px">Timeout (s)</label>
                        <input type="number" name="timeout" class="hims-input" min="5" max="120" value="{{ $hr1['timeout'] ?? 30 }}">
                    </div>
                    <div class="col-6 d-flex align-items-end">
                        <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;margin-bottom:8px;cursor:pointer">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked($hr1['is_active'] ?? true)> Active
                        </label>
                    </div>
                </div>
                <button type="submit" class="btn-hims btn-hims-primary btn-sm"><i class="bi bi-save"></i> Save HR1</button>
            </form>
            <div class="d-flex gap-2 mt-2" style="flex-wrap:wrap">
                <form method="POST" action="{{ route('system-connections.hr1.test') }}">@csrf
                    <button type="submit" class="btn-hims btn-hims-outline btn-sm"><i class="bi bi-plug"></i> Test HR1</button>
                </form>
                <form method="POST" action="{{ route('system-connections.hr1.sync') }}">@csrf
                    <button type="submit" class="btn-hims btn-hims-ghost btn-sm"><i class="bi bi-arrow-repeat"></i> Sync HR1</button>
                </form>
            </div>
        </div>
    </div>

    {{-- HR2 --}}
    <div class="col-lg-4">
        <div class="hims-card" style="padding:20px;height:100%">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <h3 style="font-size:16px;font-weight:700;margin:0">HR2 (Competencies &amp; Talent)</h3>
                <span class="hims-badge {{ ($hr2['last_sync_status'] ?? 'idle') === 'success' ? 'green' : (($hr2['last_sync_status'] ?? 'idle') === 'error' ? 'red' : 'gray') }}">
                    {{ ucfirst($hr2['last_sync_status'] ?? 'idle') }}
                </span>
            </div>
            <p style="font-size:12px;color:#64748b;margin-bottom:8px">{{ $hr2['last_sync_message'] ?? 'Pulls competency frameworks and assessments.' }}</p>
            @isset($hr2WmsStats)
                <p style="font-size:12px;color:#64748b;margin-bottom:12px">
                    Attendance Batches: <strong>{{ $hr2WmsStats['attendance_batches'] }}</strong> ({{ $hr2WmsStats['attendance_records'] }} rows) &bull;
                    Events Sent: <strong>{{ $hr2WmsStats['outbound_sent'] }}</strong>
                </p>
            @endisset
            <form method="POST" action="{{ route('system-connections.hr2.save') }}">
                @csrf
                <div class="mb-2">
                    <label class="hims-label" style="font-size:12px">Base URL (HTTPS)</label>
                    <input type="url" name="base_url" class="hims-input" value="{{ old('base_url', $hr2['base_url'] ?? '') }}" placeholder="https://hr2.djnrmhs.com/api/v1">
                </div>
                <div class="mb-2">
                    <label class="hims-label" style="font-size:12px">Bearer Token / API Key</label>
                    <input type="password" name="api_key" class="hims-input" placeholder="{{ !empty($hr2['api_key']) ? '••••••••'.substr($hr2['api_key'], -4).' (leave blank to keep)' : 'Enter token' }}">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="hims-label" style="font-size:12px">Timeout (s)</label>
                        <input type="number" name="timeout" class="hims-input" min="5" max="120" value="{{ $hr2['timeout'] ?? 30 }}">
                    </div>
                    <div class="col-6 d-flex align-items-end">
                        <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;margin-bottom:8px;cursor:pointer">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked($hr2['is_active'] ?? true)> Active
                        </label>
                    </div>
                </div>
                <button type="submit" class="btn-hims btn-hims-primary btn-sm"><i class="bi bi-save"></i> Save HR2</button>
            </form>
            <div class="d-flex gap-2 mt-2" style="flex-wrap:wrap">
                <form method="POST" action="{{ route('system-connections.hr2.test') }}">@csrf
                    <button type="submit" class="btn-hims btn-hims-outline btn-sm"><i class="bi bi-plug"></i> Test HR2</button>
                </form>
                <form method="POST" action="{{ route('system-connections.hr2.sync') }}">@csrf
                    <button type="submit" class="btn-hims btn-hims-ghost btn-sm"><i class="bi bi-arrow-repeat"></i> Sync HR2</button>
                </form>
                <form method="POST" action="{{ route('system-connections.hr2.sync-attendance') }}">@csrf
                    <button type="submit" class="btn-hims btn-hims-ghost btn-sm"><i class="bi bi-calendar-check"></i> Request Attendance</button>
                </form>
            </div>
        </div>
    </div>

    {{-- Payroll --}}
    <div class="col-lg-4">
        <div class="hims-card" style="padding:20px;height:100%">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <h3 style="font-size:16px;font-weight:700;margin:0">Payroll (Performance Ratings)</h3>
                <span class="hims-badge {{ ($payroll['last_sync_status'] ?? 'idle') === 'success' ? 'green' : (($payroll['last_sync_status'] ?? 'idle') === 'error' ? 'red' : 'gray') }}">
                    {{ ucfirst($payroll['last_sync_status'] ?? 'idle') }}
                </span>
            </div>
            <p style="font-size:12px;color:#64748b;margin-bottom:8px">
                Sent: <strong>{{ $payrollStats['sent'] }}</strong> &bull;
                Final Pending: <strong>{{ $payrollStats['pending'] }}</strong> &bull;
                Drafts (in Performance): <strong>{{ $payrollStats['drafts'] ?? 0 }}</strong> &bull;
                Failed: <strong>{{ $payrollStats['failed'] }}</strong>
            </p>
            @if(($payrollStats['drafts'] ?? 0) > 0 && ($payrollStats['pending'] ?? 0) === 0)
            <p style="font-size:11.5px;color:#b45309;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:6px 10px;margin-bottom:10px">
                <i class="bi bi-info-circle"></i> {{ $payrollStats['drafts'] }} review(s) in <a href="{{ route('performance.index') }}" style="color:#92400e;font-weight:600">Performance</a> are still <strong>draft</strong>. Finalize them (as Supervisor/HR Manager) to push to Payroll.
            </p>
            @endif
            <form method="POST" action="{{ route('system-connections.payroll.save') }}">
                @csrf
                <div class="mb-2">
                    <label class="hims-label" style="font-size:12px">Base URL (HTTPS)</label>
                    <input type="url" name="base_url" class="hims-input" value="{{ old('base_url', $payroll['base_url'] ?? 'https://payroll.djnrmhs.com') }}" required placeholder="https://payroll.djnrmhs.com">
                </div>
                <div class="mb-2">
                    <label class="hims-label" style="font-size:12px">HR3 Receiver Token</label>
                    <input type="password" name="api_key" class="hims-input" placeholder="{{ !empty($payroll['api_key']) ? '••••••••'.substr($payroll['api_key'], -4).' (leave blank to keep)' : 'Enter PAYROLL_HR3_TOKEN' }}">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="hims-label" style="font-size:12px">Timeout (s)</label>
                        <input type="number" name="timeout" class="hims-input" min="5" max="120" value="{{ $payroll['timeout'] ?? 30 }}">
                    </div>
                    <div class="col-6 d-flex align-items-end">
                        <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;margin-bottom:8px;cursor:pointer">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked($payroll['is_active'] ?? true)> Active
                        </label>
                    </div>
                </div>
                <button type="submit" class="btn-hims btn-hims-primary btn-sm"><i class="bi bi-save"></i> Save Payroll</button>
            </form>
            <div class="d-flex gap-2 mt-2" style="flex-wrap:wrap">
                <form method="POST" action="{{ route('system-connections.payroll.test') }}">@csrf
                    <button type="submit" class="btn-hims btn-hims-outline btn-sm"><i class="bi bi-plug"></i> Test Payroll</button>
                </form>
                <form method="POST" action="{{ route('system-connections.payroll.sync') }}">@csrf
                    <button type="submit" class="btn-hims btn-hims-ghost btn-sm"><i class="bi bi-cloud-arrow-up"></i> Push Pending</button>
                </form>
                <form method="POST" action="{{ route('system-connections.payroll.test-dummy') }}" onsubmit="return confirm('Send a dummy test rating (TEST-DUMMY-001) to Payroll for testing only?')">@csrf
                    <button type="submit" class="btn-hims btn-hims-outline btn-sm" style="border-color:#d97706;color:#b45309"><i class="bi bi-flask"></i> Send Dummy Test</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
