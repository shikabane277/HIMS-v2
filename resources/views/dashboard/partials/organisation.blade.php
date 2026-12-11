{{-- Admin / HR manager view: whole-organisation workforce decision support. --}}

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('employees.index') }}" class="stat-card animate-in">
            <div class="stat-icon"><i class="bi bi-people"></i></div>
            <div class="stat-value">{{ $stats['headcount'] ?? 0 }}</div>
            <div class="stat-label">Active Employees</div>
            <div class="stat-change up"><i class="bi bi-people"></i> {{ ($headcount_by_department ?? collect())->count() }} departments</div>
        </a>
    </div>
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('performance.reviews.index') }}" class="stat-card animate-in" style="animation-delay:.06s">
            <div class="stat-icon"><i class="bi bi-clipboard-data"></i></div>
            <div class="stat-value">{{ $stats['pending_reviews'] ?? 0 }}</div>
            <div class="stat-label">Reviews In Progress</div>
            <div class="stat-change up"><i class="bi bi-arrow-up-right"></i> Not yet completed</div>
        </a>
    </div>
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('competency.credentials.index') }}" class="stat-card animate-in" style="animation-delay:.12s">
            <div class="stat-icon"><i class="bi bi-exclamation-circle"></i></div>
            <div class="stat-value">{{ $stats['expiring_credentials'] ?? 0 }}</div>
            <div class="stat-label">Expiring Licenses</div>
            <div class="stat-change down"><i class="bi bi-exclamation-triangle"></i> {{ $stats['expired_credentials'] ?? 0 }} already expired</div>
        </a>
    </div>
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('competency.gap.index') }}" class="stat-card animate-in" style="animation-delay:.18s">
            <div class="stat-icon"><i class="bi bi-bullseye"></i></div>
            <div class="stat-value">{{ $stats['critical_gaps'] ?? 0 }}</div>
            <div class="stat-label">Critical Skill Gaps</div>
            <div class="stat-change down"><i class="bi bi-dash-circle"></i> 2+ levels below required</div>
        </a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('learning.index') }}" class="stat-card animate-in">
            <div class="stat-icon"><i class="bi bi-mortarboard"></i></div>
            <div class="stat-value">{{ $stats['active_enrollments'] ?? 0 }}</div>
            <div class="stat-label">Active Enrollments</div>
        </a>
    </div>
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('training.index') }}" class="stat-card animate-in" style="animation-delay:.06s">
            <div class="stat-icon"><i class="bi bi-calendar-event"></i></div>
            <div class="stat-value">{{ $stats['upcoming_sessions'] ?? 0 }}</div>
            <div class="stat-label">Upcoming Sessions</div>
        </a>
    </div>
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('learning.assignments.index') }}" class="stat-card animate-in" style="animation-delay:.12s">
            <div class="stat-icon"><i class="bi bi-exclamation-triangle"></i></div>
            <div class="stat-value">{{ $stats['overdue_training'] ?? 0 }}</div>
            <div class="stat-label">Overdue Required Training</div>
            <div class="stat-change down"><i class="bi bi-clock-history"></i> Past the required-by date</div>
        </a>
    </div>
    @if(isset($system))
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('users.index') }}" class="stat-card animate-in" style="animation-delay:.18s">
            <div class="stat-icon"><i class="bi bi-shield-lock"></i></div>
            <div class="stat-value">{{ $system['user_accounts'] ?? 0 }}</div>
            <div class="stat-label">Login Accounts</div>
            @if(($system['unlinked_accounts'] ?? 0) > 0)
            <div class="stat-change down"><i class="bi bi-link-45deg"></i> {{ $system['unlinked_accounts'] }} not linked to staff</div>
            @endif
        </a>
    </div>
    @elseif(isset($unassessed_employees))
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('competency.index') }}" class="stat-card animate-in" style="animation-delay:.18s">
            <div class="stat-icon"><i class="bi bi-pencil-square"></i></div>
            <div class="stat-value">{{ $unassessed_employees }}</div>
            <div class="stat-label">Never Assessed</div>
            <div class="stat-change down"><i class="bi bi-exclamation-circle"></i> No competency record</div>
        </a>
    </div>
    @endif
</div>

@if(isset($system))
<div class="hims-card mb-4 animate-in" style="padding:18px 22px">
    <div class="d-flex justify-content-between align-items-center" style="flex-wrap:wrap;gap:12px">
        <div>
            <h5 style="font-size:15px;font-weight:700;margin:0"><i class="bi bi-sliders text-primary-hims"></i> Platform Administration (Read-Only on Workforce Data)</h5>
            <div style="font-size:12.5px;color:#64748b;margin-top:3px">
                TOTP Users: <strong>{{ $system['totp_enabled_users'] ?? 0 }}</strong> &bull;
                Notification Emails: <strong>{{ !empty($system['notification_emails_enabled']) ? 'Enabled' : 'Disabled' }}</strong> &bull;
                Connected Systems: <strong>{{ $system['integrations_connected'] ?? 0 }}/{{ $system['integrations_total'] ?? 0 }}</strong> &bull;
                Audit Entries: <strong>{{ number_format($system['audit_logs_total'] ?? 0) }}</strong>
            </div>
        </div>
        <div class="d-flex gap-2" style="flex-wrap:wrap">
            <a href="{{ route('settings.system-administration') }}" class="btn-hims btn-hims-primary btn-sm">System Settings</a>
            <a href="{{ route('integrations.index') }}" class="btn-hims btn-hims-outline btn-sm">Integrations</a>
            <a href="{{ route('system-connections.index') }}" class="btn-hims btn-hims-outline btn-sm">System Connections</a>
            <a href="{{ route('audit-logs.index') }}" class="btn-hims btn-hims-outline btn-sm">Audit Logs</a>
        </div>
    </div>
</div>
@endif

<div class="row g-3 mb-4">
    {{-- Headcount by department --}}
    <div class="col-lg-5">
        <div class="hims-card animate-in">
            <div class="card-header"><h5><i class="bi bi-building"></i> Workforce by Department</h5></div>
            <div class="card-body d-flex flex-column gap-2">
                @php $maxHead = max(1, ($headcount_by_department ?? collect())->max('headcount') ?? 1); @endphp
                @forelse($headcount_by_department ?? [] as $dept)
                <div>
                    <div style="display:flex;justify-content:space-between;font-size:12.5px;margin-bottom:4px">
                        <span style="font-weight:600">{{ $dept->name }}</span>
                        <span style="color:#6b7280">{{ $dept->headcount }}</span>
                    </div>
                    <div style="height:7px;background:#f1f5f9;border-radius:6px;overflow:hidden">
                        <div style="height:100%;width:{{ round(($dept->headcount / $maxHead) * 100) }}%;background:var(--hims-primary);border-radius:6px"></div>
                    </div>
                </div>
                @empty
                <div style="text-align:center;color:#9ca3af;padding:20px">No departments yet.</div>
                @endforelse
            </div>
        </div>
    </div>

    {{-- Weakest competencies org-wide --}}
    <div class="col-lg-7">
        <div class="hims-card animate-in" style="animation-delay:.06s">
            <div class="card-header">
                <h5><i class="bi bi-graph-down-arrow"></i> Largest Skill Gaps</h5>
                @can('run-gap-analysis')
                <a href="{{ route('competency.gap.index') }}" class="btn-hims btn-hims-ghost btn-sm">AI Analysis</a>
                @endcan
            </div>
            <div class="card-body" style="padding:0">
                <table class="hims-table">
                    <thead><tr><th>Competency</th><th>Required</th><th>Avg</th><th>Gap</th><th>Assessed</th></tr></thead>
                    <tbody>
                        @forelse($competency_hotspots ?? [] as $row)
                        <tr>
                            <td data-label="Competency"><strong>{{ $row->competency_name }}</strong></td>
                            <td data-label="Required">{{ $row->required_proficiency }}/5</td>
                            <td data-label="Avg">{{ number_format((float) $row->avg_proficiency, 2) }}</td>
                            <td data-label="Gap"><span class="gap-chip negative">{{ number_format((float) $row->avg_gap, 2) }}</span></td>
                            <td data-label="Assessed">{{ $row->assessed }}</td>
                        </tr>
                        @empty
                        <tr><td colspan="5" class="text-center" style="color:#9ca3af;padding:28px">No gaps recorded — every assessed competency meets its requirement.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
</div>

{{-- Performance Trends Chart --}}
<div class="hims-card mb-4 animate-in">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5><i class="bi bi-graph-up text-primary-hims"></i> Evaluation Score Trends</h5>
        <span class="text-muted" style="font-size:12.5px"><i class="bi bi-clock-history"></i> Hospital-wide Review Trajectory</span>
    </div>
    <div class="card-body" style="padding:16px 20px">
        <div style="height:200px;position:relative">
            <canvas id="dashboardTrendChart"></canvas>
        </div>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-12">
        <div class="hims-card animate-in">
            <div class="card-header">
                <h5><i class="bi bi-activity"></i> Recent Performance Reviews</h5>
                <a href="{{ route('performance.reviews.index') }}" class="btn-hims btn-hims-ghost btn-sm">View All</a>
            </div>
            <div class="card-body" style="padding:0">
                <table class="hims-table">
                    <thead><tr><th>Employee</th><th>Cycle</th><th>Status</th><th>Score</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse($recent_reviews ?? [] as $review)
                        <tr>
                            <td data-label="Employee"><strong>{{ $review->employee_name ?? 'N/A' }}</strong></td>
                            <td data-label="Cycle">{{ $review->cycle_name ?? '—' }}</td>
                            <td data-label="Status">
                                <span class="hims-badge {{ $review->status === 'completed' ? 'green' : ($review->status === 'draft' ? 'gray' : 'yellow') }}">
                                    {{ ucfirst(str_replace('_',' ',$review->status ?? 'draft')) }}
                                </span>
                            </td>
                            <td data-label="Score">{{ $review->overall_score ? number_format($review->overall_score,2).'/5.00' : '—' }}</td>
                            <td data-label="Action"><a href="{{ route('performance.show', $review->review_id) }}" class="btn-hims btn-hims-ghost btn-sm">View</a></td>
                        </tr>
                        @empty
                        <tr><td colspan="5" class="text-center" style="color:#9ca3af;padding:32px">No reviews yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="hims-card animate-in">
            <div class="card-header">
                <h5>⚠️ Succession Risk</h5>
                @can('view-succession')
                <a href="{{ route('succession.index') }}" class="btn-hims btn-hims-ghost btn-sm">All</a>
                @endcan
            </div>
            <div class="card-body" style="padding:0">
                <table class="hims-table">
                    <thead><tr><th>Position</th><th>Risk</th><th>Ready</th></tr></thead>
                    <tbody>
                        @forelse($risk_positions ?? [] as $pos)
                        <tr>
                            <td data-label="Position">
                                <strong>{{ $pos->position_title }}</strong>
                                <div style="font-size:11px;color:#9ca3af">{{ $pos->department_name ?? '—' }}</div>
                            </td>
                            <td data-label="Risk">
                                <span class="hims-badge {{ $pos->vacancy_risk === 'critical' ? 'red' : ($pos->vacancy_risk === 'high' ? 'yellow' : 'green') }}">
                                    {{ ucfirst($pos->vacancy_risk) }}
                                </span>
                            </td>
                            <td data-label="Ready">
                                <span class="hims-badge {{ ($pos->candidates ?? 0) > 0 ? 'green' : 'red' }}">
                                    {{ $pos->ready_successors ?? 0 }}
                                </span>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="3" class="text-center" style="color:#9ca3af;padding:24px">No high-risk role is missing a ready successor.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="hims-card animate-in" style="animation-delay:.06s">
            <div class="card-header">
                <h5>🪪 Credential Alerts</h5>
                <a href="{{ route('competency.credentials.index') }}" class="btn-hims btn-hims-ghost btn-sm">All</a>
            </div>
            <div class="card-body d-flex flex-column gap-2">
                @forelse($credential_alerts ?? [] as $cred)
                <div style="display:flex;align-items:center;justify-content:space-between;padding:9px 11px;background:{{ $cred->status === 'expired' ? '#fee2e2' : '#fef3c7' }};border-radius:8px">
                    <div>
                        <div style="font-size:12.5px;font-weight:600">{{ $cred->employee_name }}</div>
                        <div style="font-size:11.5px;color:#6b7280">{{ $cred->credential_type }}</div>
                        <div style="font-size:11px;margin-top:2px">Expires <strong>{{ $cred->expiry_date }}</strong></div>
                    </div>
                    <span class="hims-badge {{ $cred->status === 'expired' ? 'red' : 'yellow' }}">
                        {{ $cred->status === 'expired' ? 'Expired' : 'Soon' }}
                    </span>
                </div>
                @empty
                <div style="text-align:center;color:#9ca3af;padding:20px">All credentials current ✅</div>
                @endforelse
            </div>
        </div>
    </div>
</div>
