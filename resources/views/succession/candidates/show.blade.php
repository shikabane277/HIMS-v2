@extends('layouts.hims')
@section('title',$candidate->employee_name)
@section('page-title','Succession Planning')
@section('breadcrumb','HIMS / Succession / Candidate')
@section('content')

@php
    $readinessLabels = [
        'ready_now'  => 'Ready Now',
        '1_2_years'  => 'Ready in 1–2 Years',
        '2_5_years'  => 'Ready in 2–5 Years',
        'long_term'  => 'Long Term',
    ];
    $nineBoxLabels = [
        'star' => 'Star', 'high' => 'High Performer', 'solid' => 'Solid Performer',
        'potential' => 'High Potential', 'core' => 'Core Player', 'avg' => 'Average Performer',
        'diamond' => 'Rough Diamond', 'inconsist' => 'Inconsistent', 'under' => 'Underperformer',
    ];
    $readiness = (string) $candidate->readiness_level;
@endphp

<div class="d-flex justify-content-between align-items-center mb-4" style="flex-wrap:wrap;gap:12px">
    <div>
        <h2 style="font-size:20px;font-weight:700;margin:0">{{ $candidate->employee_name }}</h2>
        <p style="color:#6b7280;font-size:13px;margin:4px 0 0">
            {{ $candidate->current_title ?? 'No current title' }}
            <i class="bi bi-arrow-right" style="margin:0 4px"></i>
            <strong style="color:var(--hims-text-dark)">{{ $candidate->target_title }}</strong>
        </p>
    </div>
    <div class="d-flex gap-2">
        @can('manage-succession')
        <a href="{{ route('succession.candidates.edit', $candidate->candidate_id) }}" class="btn-hims btn-hims-primary">
            <i class="bi bi-pencil"></i> Edit
        </a>
        @endcan
        <a href="{{ route('succession.positions.show', $candidate->position_id) }}" class="btn-hims btn-hims-ghost">
            <i class="bi bi-arrow-left"></i> Back to Position
        </a>
    </div>
</div>

@if(session('success'))
    <div class="hims-alert success mb-3" data-auto-dismiss><i class="bi bi-check-circle-fill"></i> {{ session('success') }}</div>
@endif

@if($errors->any())
    <div class="hims-alert error mb-3">
        <i class="bi bi-exclamation-triangle-fill"></i>
        <ul style="margin:4px 0 0 18px;padding:0">
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    </div>
@endif

@if($canSeeConfidential)
<div class="row g-3 mb-4">
    <div class="col-md-3 col-6">
        <div class="stat-card animate-in">
            <div class="stat-icon" style="background:#dcfce7;color:#16a34a"><i class="bi bi-speedometer2"></i></div>
            <div class="stat-value">{{ $candidate->performance_score }}<span style="font-size:14px;color:#9ca3af">/5</span></div>
            <div class="stat-label">Performance</div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="stat-card animate-in">
            <div class="stat-icon" style="background:#eef2ff;color:#4f46e5"><i class="bi bi-graph-up-arrow"></i></div>
            <div class="stat-value">{{ $candidate->potential_score }}<span style="font-size:14px;color:#9ca3af">/5</span></div>
            <div class="stat-label">Potential</div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="stat-card animate-in">
            <div class="stat-icon" style="background:#e0f2fe;color:#0284c7"><i class="bi bi-grid-3x3"></i></div>
            <div class="stat-value" style="font-size:16px">{{ $nineBoxLabels[$candidate->nine_box_label] ?? ($candidate->nine_box_label ?? '—') }}</div>
            <div class="stat-label">9-Box Placement</div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="stat-card animate-in">
            <div class="stat-icon" style="background:#fef3c7;color:#d97706"><i class="bi bi-hourglass-split"></i></div>
            <div class="stat-value" style="font-size:16px">{{ $readinessLabels[$readiness] ?? ucfirst(str_replace('_',' ', $readiness)) }}</div>
            <div class="stat-label">Readiness</div>
        </div>
    </div>
</div>
@endif

@if($canSeeConfidential && $qualification)
@php
    $q = $qualification;
    $reqCreds = collect(json_decode((string) ($position->required_credentials ?? '[]'), true) ?: [])->implode(', ');
@endphp
<div class="hims-card mb-3" id="promotion-qualification">
    <div class="card-header" style="flex-wrap:wrap;gap:8px">
        <h5><i class="bi bi-ladder"></i> Promotion qualification — {{ $candidate->target_title }}</h5>
        @if($candidate->status === 'promoted')
            <span class="hims-badge green"><i class="bi bi-check2-circle"></i> Promoted {{ $candidate->promoted_at ? \Carbon\Carbon::parse($candidate->promoted_at)->format('d M Y') : '' }}</span>
        @elseif($q['qualified'])
            <span class="hims-badge green"><i class="bi bi-patch-check-fill"></i> Qualified · {{ $q['passed'] }}/{{ $q['total'] }} checks</span>
        @else
            <span class="hims-badge yellow"><i class="bi bi-hourglass-split"></i> Not yet qualified · {{ $q['passed'] }}/{{ $q['total'] }} checks</span>
        @endif
    </div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-lg-7">
                <ul style="list-style:none;margin:0;padding:0;display:grid;gap:8px">
                    @foreach($q['checks'] as $check)
                    <li style="display:flex;gap:10px;align-items:flex-start;font-size:13px">
                        @if($check['passed'] === true)
                            <i class="bi bi-check-circle-fill" style="color:#16a34a;font-size:17px"></i>
                        @elseif($check['passed'] === false)
                            <i class="bi bi-x-circle-fill" style="color:#dc2626;font-size:17px"></i>
                        @else
                            <i class="bi bi-dash-circle" style="color:#9ca3af;font-size:17px"></i>
                        @endif
                        <div>
                            <strong>{{ $check['label'] }}</strong>
                            <div style="color:#6b7280;font-size:12px">{{ $check['detail'] }}
                                @if(! empty($check['gaps_url']))<a href="{{ $check['gaps_url'] }}" style="margin-left:4px">View gap analysis</a>@endif
                            </div>
                        </div>
                    </li>
                    @endforeach
                </ul>
                <p style="font-size:12px;color:#6b7280;margin:12px 0 0"><i class="bi bi-info-circle"></i> HR3 checks whether the candidate qualifies. The new position and salary grade are applied in HR1 after promotion.</p>
            </div>
            <div class="col-lg-5">
                @can('manage-succession')
                    @if($candidate->status !== 'promoted')
                    <form method="POST" action="{{ route('succession.candidates.promote', $candidate->candidate_id) }}" onsubmit="return confirm('Confirm promotion of {{ addslashes($candidate->employee_name) }} to {{ addslashes($candidate->target_title) }}?')" style="border:1px solid var(--hims-border);border-radius:10px;padding:14px;margin-bottom:12px">
                        @csrf
                        <div class="hims-label" style="margin-bottom:6px">Promote into this position</div>
                        @unless($q['qualified'])
                            <label class="hims-label" for="override_reason" style="font-weight:500;color:#92400e">Not all checks pass — justification required to promote anyway</label>
                            <textarea name="override_reason" id="override_reason" class="hims-input" rows="3" minlength="15" maxlength="1000" placeholder="Why is promotion justified despite the open items?" required></textarea>
                        @endunless
                        <button type="submit" class="btn-hims btn-hims-primary mt-2" @if(! in_array($candidate->status, ['approved'], true)) disabled title="Approve the nomination first" @endif>
                            <i class="bi bi-arrow-up-circle"></i> {{ $q['qualified'] ? 'Promote' : 'Promote with override' }}
                        </button>
                    </form>
                    @elseif($candidate->promotion_override_reason)
                        <div class="hims-alert warning"><i class="bi bi-exclamation-triangle"></i> Promoted with override: {{ $candidate->promotion_override_reason }}</div>
                    @endif
                    @if($candidate->status === 'promoted')
                        @php
                            $promoCertCode = \Illuminate\Support\Facades\DB::table('recognition_certificates')
                                ->where('source_table', 'succession_candidates')
                                ->where('source_id', $candidate->candidate_id)
                                ->value('certificate_code');
                        @endphp
                        @if($promoCertCode)
                        <div class="d-flex gap-2 mb-3" style="flex-wrap:wrap">
                            <a href="{{ route('recognition.certificates.show', $promoCertCode) }}" class="btn-hims btn-hims-outline btn-sm">
                                <i class="bi bi-patch-check"></i> View Promotion Certificate
                            </a>
                            <a href="{{ route('recognition.certificates.pdf', $promoCertCode) }}" class="btn-hims btn-hims-primary btn-sm">
                                <i class="bi bi-file-earmark-pdf"></i> Download PDF
                            </a>
                        </div>
                        @endif
                    @endif

                    <details style="border:1px solid var(--hims-border);border-radius:10px;padding:10px 14px">
                        <summary style="cursor:pointer;font-weight:600;font-size:13px">Position requirements</summary>
                        <form method="POST" action="{{ route('succession.positions.requirements', $position->position_id) }}" style="display:grid;gap:10px;margin-top:10px">
                            @csrf @method('PUT')
                            <div><label class="hims-label" for="target_role_id">Target job role (competencies)</label>
                                <select name="target_role_id" id="target_role_id" class="hims-input">
                                    <option value="">— not set —</option>
                                    @foreach($roles as $r)<option value="{{ $r->role_id }}" @selected($position->target_role_id === $r->role_id)>{{ $r->role_name }}</option>@endforeach
                                </select></div>
                            <div class="d-flex gap-2">
                                <div style="flex:1"><label class="hims-label" for="min_performance_score">Min. score</label><input type="number" step="0.05" min="1" max="5" name="min_performance_score" id="min_performance_score" class="hims-input" placeholder="3.50" value="{{ $position->min_performance_score }}"></div>
                                <div style="flex:1"><label class="hims-label" for="min_years_service">Min. years</label><input type="number" min="0" max="40" name="min_years_service" id="min_years_service" class="hims-input" value="{{ $position->min_years_service }}"></div>
                            </div>
                            <div><label class="hims-label" for="required_credentials">Required credentials <span style="font-weight:400;color:#6b7280">(comma-separated)</span></label><input type="text" name="required_credentials" id="required_credentials" class="hims-input" maxlength="500" placeholder="e.g. PRC License, BLS Certification, ACLS Certification" value="{{ $reqCreds }}"></div>
                            <button class="btn-hims btn-hims-outline btn-sm" type="submit"><i class="bi bi-save"></i> Save requirements</button>
                        </form>
                    </details>
                @endcan
            </div>
        </div>
    </div>
</div>
@endif

<div class="row g-3">
    @if($canSeeConfidential)<div class="col-lg-4">
        <div class="hims-card" style="height:100%">
            <div class="card-header"><h5><i class="bi bi-info-circle"></i> Nomination</h5></div>
            <div class="card-body">
                <div style="display:grid;gap:12px;font-size:13px">
                    <div>
                        <div class="hims-label" style="margin-bottom:2px">Status</div>
                        <span class="hims-badge {{ in_array($candidate->status, ['approved', 'promoted'], true) ? 'green' : (in_array($candidate->status, ['rejected', 'closed'], true) ? 'red' : 'yellow') }}">
                            {{ ucfirst(str_replace('_',' ', (string) $candidate->status)) }}
                        </span>
                    </div>
                    <div>
                        <div class="hims-label" style="margin-bottom:2px">Nominated</div>
                        {{ $candidate->nominated_at ? \Carbon\Carbon::parse($candidate->nominated_at)->format('d M Y') : '—' }}
                    </div>
                    <div>
                        <div class="hims-label" style="margin-bottom:2px">Reviewed</div>
                        {{ $candidate->reviewed_at ? \Carbon\Carbon::parse($candidate->reviewed_at)->format('d M Y') : 'Not yet reviewed' }}
                    </div>
                    <div>
                        <div class="hims-label" style="margin-bottom:2px">Approved</div>
                        {{ $candidate->approved_at ? \Carbon\Carbon::parse($candidate->approved_at)->format('d M Y') : 'Not yet approved' }}
                    </div>
                    {{-- The rationale typed into the nomination modal. This card
                         is already inside @if($canSeeConfidential), and
                         redactConfidentialCandidate() nulls the column as well —
                         the controller is the authorization, the wrapper is not. --}}
                    <div>
                        <div class="hims-label" style="margin-bottom:2px">Notes</div>
                        @if(filled($candidate->nomination_notes))
                            <p style="white-space:pre-line;margin:0;color:#374151">{{ $candidate->nomination_notes }}</p>
                        @else
                            <span style="color:#9ca3af">No rationale recorded</span>
                        @endif
                    </div>
                    @can('manage-succession')
                    <div style="border-top:1px solid var(--hims-border);padding-top:12px;margin-top:4px">
                        <div class="hims-label" style="margin-bottom:8px">Succession Approval Workflow</div>
                        <div class="d-flex gap-2" style="flex-wrap:wrap">
                            @if(! in_array($candidate->status, ['approved', 'promoted'], true))
                            <form method="POST" action="{{ route('succession.candidates.approve', $candidate->candidate_id) }}" onsubmit="return confirm('Approve nomination for {{ addslashes($candidate->employee_name) }}?')">
                                @csrf
                                <button type="submit" class="btn-hims btn-hims-primary btn-sm" style="background:#16a34a;border-color:#16a34a">
                                    <i class="bi bi-check-circle-fill"></i> Approve Nomination
                                </button>
                            </form>
                            @endif

                            @if(! in_array($candidate->status, ['rejected', 'promoted'], true))
                            <form method="POST" action="{{ route('succession.candidates.reject', $candidate->candidate_id) }}" onsubmit="return confirm('Reject nomination for {{ addslashes($candidate->employee_name) }}?')">
                                @csrf
                                <button type="submit" class="btn-hims btn-sm" style="background:#fee2e2;color:#dc2626;border:none;border-radius:8px;padding:6px 12px;cursor:pointer">
                                    <i class="bi bi-x-circle"></i> Reject
                                </button>
                            </form>
                            @endif

                            <form method="POST" action="{{ route('succession.candidates.withdraw', $candidate->candidate_id) }}" onsubmit="return confirm('Withdraw candidate from pipeline?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn-hims btn-hims-ghost btn-sm" style="color:#6b7280">
                                    Withdraw
                                </button>
                            </form>
                        </div>
                    </div>
                    @endcan
                </div>
            </div>
        </div>
    </div>

    @endif
    <div class="{{ $canSeeConfidential ? 'col-lg-8' : 'col-12' }}">
        @php
            $doneCount = $dev_paths->where('status','completed')->count();
            $devPct    = $dev_paths->count() ? (int) round(100 * $doneCount / $dev_paths->count()) : 0;
        @endphp
        <div class="hims-card" style="height:100%">
            <div class="card-header">
                <h5><i class="bi bi-signpost-split"></i> Leadership Development Path</h5>
                <span style="font-size:11.5px;color:#9ca3af">
                    {{ $doneCount }}/{{ $dev_paths->count() }} complete &middot; {{ $devPct }}%
                </span>
            </div>
            @if($dev_paths->count())
            <div style="padding:12px 16px 0">
                <div class="hims-progress"><div class="hims-progress-bar" style="width:{{ $devPct }}%"></div></div>
            </div>
            @endif
            <div class="card-body" style="padding:0">
                <table class="hims-table">
                    <thead>
                        <tr>
                            <th>Milestone</th>
                            <th>Type</th>
                            <th>Target</th>
                            <th>Status</th>
                            <th style="width:1%"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($dev_paths as $path)
                        <tr>
                            <td data-label="Milestone">
                                <strong>{{ $path->milestone_title }}</strong>
                                @if($path->description)
                                <div style="font-size:11px;color:#6b7280;margin-top:3px;max-width:320px">{{ $path->description }}</div>
                                @endif
                            </td>
                            <td data-label="Type">{{ $path->milestone_type ? ucfirst(str_replace('_',' ', $path->milestone_type)) : '—' }}</td>
                            <td data-label="Target">
                                {{ $path->target_date ? \Carbon\Carbon::parse($path->target_date)->format('d M Y') : '—' }}
                                @if($path->completed_date)
                                <div style="font-size:11px;color:#16a34a">done {{ \Carbon\Carbon::parse($path->completed_date)->format('d M Y') }}</div>
                                @endif
                            </td>
                            <td data-label="Status">
                                {{-- Inline status change: one select that submits itself. --}}
                                <form method="POST" action="{{ route('succession.milestones.update', [$candidate->candidate_id, $path->path_id]) }}">
                                    @csrf
                                    @method('PUT')
                                    <select name="status" onchange="this.form.submit()"
                                            class="hims-input hims-select"
                                            style="width:132px;padding:5px 10px;font-size:12px">
                                        @foreach(['not_started'=>'Not started','in_progress'=>'In progress','completed'=>'Completed'] as $val => $text)
                                            <option value="{{ $val }}" @selected($path->status === $val)>{{ $text }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            </td>
                            <td data-label="Actions">
                                <form method="POST" action="{{ route('succession.milestones.destroy', [$candidate->candidate_id, $path->path_id]) }}"
                                      onsubmit="return confirm('Remove this milestone?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn-hims btn-hims-ghost btn-sm" title="Remove milestone">
                                        <i class="bi bi-trash" style="color:var(--hims-danger)"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="5" class="text-center" style="color:#9ca3af;padding:32px">
                            No development milestones recorded for this candidate yet.
                        </td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

{{-- Readiness evidence: what Learning and Competency actually record about this
     person, so a promotion decision can be checked against completions rather
     than against the readiness level somebody typed into the form above. --}}
<div class="row g-3 mt-1">
    <div class="col-lg-6">
        <div class="hims-card" style="height:100%">
            <div class="card-header">
                <h5><i class="bi bi-mortarboard"></i> Learning Evidence</h5>
                <span style="font-size:11.5px;color:#9ca3af">
                    {{ $evidence['training']->completed ?? 0 }}/{{ $evidence['training']->enrolled ?? 0 }} courses
                    &middot; {{ rtrim(rtrim(number_format($evidence['training']->cpd_hours ?? 0, 1), '0'), '.') }} CPD hrs
                </span>
            </div>
            <div class="card-body">
                @if(($evidence['training']->mandatory_outstanding ?? 0) > 0)
                <div class="hims-alert warning mb-3">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    {{ $evidence['training']->mandatory_outstanding }} required course(s) still unfinished.
                </div>
                @endif

                <div class="hims-label" style="margin-bottom:8px">Pathway Completion</div>
                @forelse($evidence['pathways'] as $pathway)
                <div style="margin-bottom:12px">
                    <div class="d-flex justify-content-between" style="font-size:12.5px;margin-bottom:4px">
                        <span>{{ $pathway->pathway_name }}</span>
                        <strong>{{ $pathway->completed_courses }}/{{ $pathway->total_courses }} &middot; {{ $pathway->pct }}%</strong>
                    </div>
                    <div class="hims-progress"><div class="hims-progress-bar" style="width:{{ $pathway->pct }}%"></div></div>
                </div>
                @empty
                <p style="color:#9ca3af;font-size:12.5px;margin:0">No learning pathways defined yet.</p>
                @endforelse

                @if($evidence['cycles']->isNotEmpty())
                <div class="hims-label" style="margin:16px 0 8px">Renewal Standing</div>
                @foreach($evidence['cycles']->take(4) as $cycle)
                <div class="d-flex justify-content-between align-items-center" style="font-size:12.5px;padding:6px 0;border-top:1px solid var(--hims-border)">
                    <span>{{ $cycle->label }}</span>
                    @if($cycle->risk === 'met')
                        <span class="hims-badge green">Met</span>
                    @elseif($cycle->risk === 'shortfall')
                        <span class="hims-badge red">Short {{ $cycle->hours_remaining }} hrs</span>
                    @elseif($cycle->risk === 'at_risk')
                        <span class="hims-badge yellow">{{ $cycle->hours_remaining }} hrs owed</span>
                    @else
                        <span class="hims-badge blue">On track</span>
                    @endif
                </div>
                @endforeach
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="hims-card" style="height:100%">
            <div class="card-header">
                <h5><i class="bi bi-clipboard-check"></i> Competency Proficiency</h5>
                <span style="font-size:11.5px;color:#9ca3af">
                    {{ $evidence['at_target'] }}/{{ $evidence['competencies']->count() }} at target
                </span>
            </div>
            <div class="card-body" style="padding:0">
                <table class="hims-table">
                    <thead><tr><th>Competency</th><th>Standard</th><th>Current</th><th>Required</th><th></th></tr></thead>
                    <tbody>
                        @forelse($evidence['competencies']->take(10) as $competency)
                        <tr>
                            <td data-label="Competency">
                                {{ $competency->competency_name }}
                                <div style="font-size:11px;color:#9ca3af">
                                    assessed {{ \Carbon\Carbon::parse($competency->assessed_date)->format('d M Y') }}
                                </div>
                            </td>
                            <td data-label="Standard" style="font-size:11.5px;color:#6b7280">{{ $competency->jci_standard_code ?: '—' }}</td>
                            <td data-label="Current"><strong>{{ $competency->current_proficiency }}</strong></td>
                            <td data-label="Required">{{ $competency->required_proficiency }}</td>
                            <td data-label="Status">
                                @if($competency->current_proficiency >= $competency->required_proficiency)
                                    <span class="hims-badge green">✓</span>
                                @else
                                    <span class="hims-badge yellow">−{{ $competency->required_proficiency - $competency->current_proficiency }}</span>
                                @endif
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="5" class="text-center" style="color:#9ca3af;padding:32px">
                            This candidate has never been assessed, so there is no proficiency evidence
                            behind their readiness level.
                        </td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($evidence['competencies']->count() > 10)
            <div style="padding:10px 16px;font-size:11.5px;color:#9ca3af">
                Showing 10 of {{ $evidence['competencies']->count() }} — newest assessment per competency.
            </div>
            @endif
        </div>
    </div>
</div>

<div class="hims-card mt-3">
    <div class="card-header"><h5><i class="bi bi-plus-circle"></i> Add Development Milestone</h5></div>
    <div class="card-body">
        <form method="POST" action="{{ route('succession.milestones.store', $candidate->candidate_id) }}">
            @csrf
            <div class="row g-3">
                <div class="col-md-5">
                    <label class="hims-label">Milestone Title *</label>
                    <input type="text" name="milestone_title" class="hims-input" required
                           value="{{ old('milestone_title') }}" maxlength="200"
                           placeholder="e.g. Complete Advanced Leadership course">
                </div>
                <div class="col-md-4">
                    <label class="hims-label">Type</label>
                    <select name="milestone_type" class="hims-input hims-select">
                        <option value="">— Select —</option>
                        @foreach(['course'=>'Course','assignment'=>'Assignment','mentoring'=>'Mentoring','rotation'=>'Rotation','certification'=>'Certification','project'=>'Project'] as $val => $text)
                            <option value="{{ $val }}" @selected(old('milestone_type') === $val)>{{ $text }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="hims-label">Target Date</label>
                    <input type="date" name="target_date" class="hims-input" value="{{ old('target_date') }}">
                </div>
                <div class="col-12">
                    <label class="hims-label">Description</label>
                    <textarea name="description" class="hims-input" rows="2" maxlength="1000"
                              placeholder="Optional detail about what this milestone involves">{{ old('description') }}</textarea>
                </div>
                <div class="col-12 d-flex justify-content-end">
                    <button type="submit" class="btn-hims btn-hims-primary">
                        <i class="bi bi-plus-lg"></i> Add Milestone
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
@endsection
