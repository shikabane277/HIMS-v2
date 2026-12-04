@extends('layouts.hims')
@section('title','Issued Certificates')
@section('page-title','Social Recognition')
@section('breadcrumb','HIMS / Recognition / Certificates')

@section('content')
<div class="d-flex justify-content-between align-items-start gap-3 mb-4" style="flex-wrap:wrap">
    <div>
        <h2 style="font-size:20px;font-weight:700;margin:0">Issued Certificates</h2>
        <p style="color:#6b7280;font-size:13px;margin:4px 0 0">
            Official certificates for awards, promotions, peer recognition, and completed training—ready to view and download as PDF.
        </p>
    </div>
    <div class="d-flex gap-2" style="flex-wrap:wrap">
        <a href="{{ route('recognition.index') }}" class="btn-hims btn-hims-outline">
            <i class="bi bi-arrow-left"></i> Recognition Wall
        </a>
        @if($canIssue)
        <button type="button" class="btn-hims btn-hims-primary" data-modal-open="issueCertificateModal">
            <i class="bi bi-patch-plus"></i> Issue Certificate
        </button>
        @endif
    </div>
</div>

@include('partials.recognition-tabs')

@if(session('success'))
    <div class="hims-alert success mb-3" data-auto-dismiss><i class="bi bi-check-circle-fill"></i> {{ session('success') }}</div>
@endif
@if(session('error'))
    <div class="hims-alert error mb-3" data-auto-dismiss><i class="bi bi-exclamation-circle-fill"></i> {{ session('error') }}</div>
@endif
@if($errors->any())
    <div class="hims-alert error mb-3"><i class="bi bi-exclamation-circle-fill"></i> {{ $errors->first() }}</div>
@endif

<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-icon"><i class="bi bi-patch-check"></i></div><div class="stat-value">{{ $stats['my_count'] }}</div><div class="stat-label">My Certificates</div></div></div>
    <div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-icon"><i class="bi bi-file-earmark-pdf"></i></div><div class="stat-value">{{ $stats['total_issued'] }}</div><div class="stat-label">Visible Issued</div></div></div>
    <div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-icon"><i class="bi bi-ladder"></i></div><div class="stat-value">{{ $stats['promotions_count'] }}</div><div class="stat-label">Promotions</div></div></div>
    <div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-icon"><i class="bi bi-award"></i></div><div class="stat-value">{{ $stats['recognitions_count'] }}</div><div class="stat-label">Awards &amp; Recognition</div></div></div>
</div>

{{-- Dedicated Personal Certificates View --}}
<div class="hims-card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5><i class="bi bi-person-badge text-primary-hims"></i> My Issued Certificates</h5>
        <span class="hims-badge green">{{ $myCertificates->count() }}</span>
    </div>
    <div class="card-body">
        @if(! $currentEmployeeId)
            <p style="margin:0;color:#6b7280;font-size:13px">Link this account to an employee profile to receive and view personal certificates.</p>
        @elseif($myCertificates->isEmpty())
            <p style="margin:0;color:#6b7280;font-size:13px">No certificates issued to you yet. Certificates appear here automatically when you receive recognition, an award, a promotion, or complete a course.</p>
        @else
            <div class="row g-3">
                @foreach($myCertificates as $mc)
                @php
                    $catLabel = $categories[$mc->category] ?? ucfirst($mc->category);
                @endphp
                <div class="col-md-6 col-xl-4">
                    <div style="border:1px solid var(--hims-border);border-radius:12px;padding:16px;background:#fff;height:100%;display:flex;flex-direction:column;gap:10px;border-top:3px solid {{ $mc->accent_color ?: '#00a86b' }}">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <span class="hims-badge {{ $mc->category === 'promotion' ? 'purple' : ($mc->category === 'course' ? 'blue' : 'green') }}">{{ $catLabel }}</span>
                            <span style="font-family:monospace;font-size:11.5px;color:#6b7280">{{ $mc->certificate_code }}</span>
                        </div>
                        <div>
                            <div style="font-weight:700;font-size:15px;color:var(--hims-text-dark)">{{ $mc->title }}</div>
                            @if($mc->subtitle)
                                <div style="font-size:13px;font-weight:600;color:{{ $mc->accent_color ?: '#00a86b' }};margin-top:2px">{{ $mc->subtitle }}</div>
                            @endif
                            @if($mc->description)
                                <p style="font-size:12.5px;color:#6b7280;margin:6px 0 0;line-height:1.45">{{ \Illuminate\Support\Str::limit($mc->description, 110) }}</p>
                            @endif
                        </div>
                        <div style="margin-top:auto;padding-top:10px;border-top:1px solid var(--hims-border-soft);display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">
                            <span style="font-size:12px;color:#6b7280">{{ \Carbon\Carbon::parse($mc->issued_date)->format('M d, Y') }}</span>
                            <div class="d-flex gap-2">
                                <a href="{{ route('recognition.certificates.show', $mc->certificate_code) }}" class="btn-hims btn-hims-outline btn-sm">
                                    <i class="bi bi-eye"></i> View
                                </a>
                                <a href="{{ route('recognition.certificates.pdf', $mc->certificate_code) }}" class="btn-hims btn-hims-primary btn-sm">
                                    <i class="bi bi-file-earmark-pdf"></i> PDF
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
                @endforeach
            </div>
        @endif
    </div>
</div>

{{-- Full Visible Certificates Registry --}}
<div class="hims-card">
    <div class="card-header d-flex justify-content-between align-items-center" style="flex-wrap:wrap;gap:10px">
        <h5><i class="bi bi-award-fill text-primary-hims"></i> All Issued Certificates ({{ $certificates->total() }})</h5>
        <form method="GET" class="d-flex gap-2 align-items-center" style="margin:0;flex-wrap:wrap">
            <input type="text" name="q" value="{{ request('q') }}" class="hims-input" placeholder="Search code, title, staff..." style="padding:6px 10px;font-size:12.5px;width:200px">
            <select name="category" class="hims-input" style="padding:6px 10px;font-size:12.5px;width:auto" onchange="this.form.submit()">
                <option value="">All Categories</option>
                @foreach($categories as $key => $label)
                    <option value="{{ $key }}" @selected(request('category') === $key)>{{ $label }}</option>
                @endforeach
            </select>
            @if($canIssue)
            <select name="status" class="hims-input" style="padding:6px 10px;font-size:12.5px;width:auto" onchange="this.form.submit()">
                <option value="">Issued</option>
                <option value="revoked" @selected(request('status') === 'revoked')>Revoked</option>
            </select>
            @endif
            <button type="submit" class="btn-hims btn-hims-outline btn-sm"><i class="bi bi-search"></i> Filter</button>
        </form>
    </div>
    <div class="card-body" style="padding:0">
        <table class="hims-table">
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Recipient</th>
                    <th>Category</th>
                    <th>Certificate</th>
                    <th>Issued Date</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($certificates as $cert)
                @php
                    $catLabel = $categories[$cert->category] ?? ucfirst($cert->category);
                @endphp
                <tr>
                    <td data-label="Code">
                        <strong style="font-family:monospace;color:var(--hims-primary-dark)">{{ $cert->certificate_code }}</strong>
                    </td>
                    <td data-label="Recipient">
                        <strong>{{ $cert->first_name }} {{ $cert->last_name }}</strong>
                        <div style="font-size:11.5px;color:#6b7280">{{ $cert->department_name ?? $cert->employee_code }}</div>
                    </td>
                    <td data-label="Category">
                        <span class="hims-badge {{ $cert->category === 'promotion' ? 'purple' : ($cert->category === 'course' ? 'blue' : 'green') }}">{{ $catLabel }}</span>
                    </td>
                    <td data-label="Certificate">
                        <strong>{{ $cert->title }}</strong>
                        @if($cert->subtitle)
                            <div style="font-size:12px;color:#6b7280">{{ $cert->subtitle }}</div>
                        @endif
                    </td>
                    <td data-label="Issued Date" style="font-size:12.5px;color:#6b7280">
                        {{ \Carbon\Carbon::parse($cert->issued_date)->format('M d, Y') }}
                    </td>
                    <td data-label="Actions">
                        <div class="d-flex gap-2" style="flex-wrap:wrap">
                            <a href="{{ route('recognition.certificates.show', $cert->certificate_code) }}" class="btn-hims btn-hims-outline btn-sm">
                                <i class="bi bi-eye"></i> View
                            </a>
                            <a href="{{ route('recognition.certificates.pdf', $cert->certificate_code) }}" class="btn-hims btn-hims-primary btn-sm">
                                <i class="bi bi-file-earmark-pdf"></i> Download PDF
                            </a>
                            @if($canIssue && $cert->status === 'issued')
                            <button type="button" class="btn-hims btn-sm" style="background:#fee2e2;color:#dc2626;border:none;padding:5px 10px"
                                    data-modal-open="revokeCertificateModal"
                                    onclick="document.getElementById('revokeCertForm').action='{{ route('recognition.certificates.revoke', $cert->certificate_id) }}';document.getElementById('revokeCertLabel').textContent='{{ addslashes($cert->certificate_code.' — '.$cert->first_name.' '.$cert->last_name) }}';">
                                <i class="bi bi-x-circle"></i>
                            </button>
                            @endif
                        </div>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="6" class="text-center" style="color:#9ca3af;padding:48px">
                        No certificates match your current filter.
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($certificates->hasPages())
    <div style="padding:16px 22px;border-top:1px solid var(--hims-border)">
        {{ $certificates->links() }}
    </div>
    @endif
</div>

@if($canIssue)
@push('modals')
<div class="hims-modal-backdrop" id="issueCertificateModal">
    <div class="hims-modal" style="max-width:520px">
        <div class="hims-modal-header">
            <h5><i class="bi bi-patch-plus text-primary-hims"></i> Issue Recognition Certificate</h5>
            <button type="button" class="hims-modal-close" data-modal-dismiss>&times;</button>
        </div>
        <form method="POST" action="{{ route('recognition.certificates.store') }}">
            @csrf
            <div class="hims-modal-body">
                <div class="mb-3">
                    <label class="hims-label">Recipient Employee *</label>
                    <select name="employee_id" class="hims-input hims-select" required>
                        <option value="">-- Select Employee --</option>
                        @foreach($employees as $emp)
                            <option value="{{ $emp->employee_id }}">{{ $emp->last_name }}, {{ $emp->first_name }} ({{ $emp->employee_code }}){{ $emp->department_name ? ' · '.$emp->department_name : '' }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="hims-label">Category *</label>
                        <select name="category" class="hims-input hims-select" required>
                            @foreach($categories as $key => $label)
                                <option value="{{ $key }}" @selected($key === 'custom')>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="hims-label">Issued Date</label>
                        <input type="date" name="issued_date" class="hims-input" value="{{ now()->toDateString() }}">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="hims-label">Certificate Title *</label>
                    <input type="text" name="title" class="hims-input" required maxlength="200" placeholder="e.g. Certificate of Recognition">
                </div>
                <div class="mb-3">
                    <label class="hims-label">Award / Achievement / Role</label>
                    <input type="text" name="subtitle" class="hims-input" maxlength="200" placeholder="e.g. Outstanding Clinical Care Q4">
                </div>
                <div class="mb-3">
                    <label class="hims-label">Citation / Description</label>
                    <textarea name="description" class="hims-input" rows="3" maxlength="2000" placeholder="Reason for issuing this certificate..."></textarea>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="hims-label">Signatory Name</label>
                        <input type="text" name="issued_by_name" class="hims-input" maxlength="150" value="Human Resources Director">
                    </div>
                    <div class="col-md-6">
                        <label class="hims-label">Signatory Title</label>
                        <input type="text" name="issued_by_title" class="hims-input" maxlength="150" value="Hospital Information &amp; Management System · HR3">
                    </div>
                </div>
            </div>
            <div class="hims-modal-footer">
                <button type="button" class="btn-hims btn-hims-outline" data-modal-dismiss>Cancel</button>
                <button type="submit" class="btn-hims btn-hims-primary"><i class="bi bi-check-circle"></i> Issue Certificate</button>
            </div>
        </form>
    </div>
</div>

<div class="hims-modal-backdrop" id="revokeCertificateModal">
    <div class="hims-modal" style="max-width:440px">
        <div class="hims-modal-header">
            <h5><i class="bi bi-x-octagon text-danger"></i> Revoke Certificate</h5>
            <button type="button" class="hims-modal-close" data-modal-dismiss>&times;</button>
        </div>
        <form method="POST" id="revokeCertForm" action="">
            @csrf
            <div class="hims-modal-body">
                <p style="font-size:13px;color:#4b5563;margin-bottom:12px">Revoking <strong id="revokeCertLabel"></strong> will mark the certificate and any PDF downloaded from it as REVOKED.</p>
                <div>
                    <label class="hims-label">Reason for Revocation *</label>
                    <textarea name="reason" class="hims-input" rows="3" required minlength="5" maxlength="500"></textarea>
                </div>
            </div>
            <div class="hims-modal-footer">
                <button type="button" class="btn-hims btn-hims-outline" data-modal-dismiss>Cancel</button>
                <button type="submit" class="btn-hims btn-hims-danger">Confirm Revoke</button>
            </div>
        </form>
    </div>
</div>
@endpush
@include('partials.modal-js')
@endif
@endsection
