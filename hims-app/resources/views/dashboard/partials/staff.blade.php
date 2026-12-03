{{-- Staff view: strictly the signed-in employee's own development picture. --}}

@if(empty($stats))
<div class="hims-card">
    <div class="card-body" style="text-align:center;padding:60px;color:#9ca3af">
        <div style="font-size:48px;margin-bottom:12px"><i class="bi bi-link-45deg" style="color:var(--hims-primary)"></i></div>
        <div style="font-size:16px;font-weight:600;color:var(--hims-text-dark);margin-bottom:6px">No employee profile linked</div>
        <p style="font-size:13px;max-width:440px;margin:0 auto">Your login is not linked to an employee record yet, so your performance, training and learning history cannot be shown. Ask HR to link your account.</p>
    </div>
</div>
@else

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        @if($is_trainee ?? false)
        <a href="{{ route('profile.edit') }}" class="stat-card animate-in">
            <div class="stat-icon"><i class="bi bi-calendar-range"></i></div>
            <div class="stat-value" style="font-size:20px">{{ ! empty($access_expires_at) ? \Carbon\Carbon::parse($access_expires_at)->format('M j, Y') : '—' }}</div>
            <div class="stat-label">Access Until</div>
            <div class="stat-change {{ ! empty($access_expires_at) && \Carbon\Carbon::parse($access_expires_at)->diffInDays(now(), true) <= 14 ? 'down' : 'up' }}"><i class="bi bi-hourglass-split"></i>
                {{ ! empty($access_expires_at) ? (int) ceil(now()->diffInDays(\Carbon\Carbon::parse($access_expires_at), false)).' day(s) left' : 'No end date set' }}</div>
        </a>
        @else
        <a href="{{ route('performance.reviews.index') }}" class="stat-card animate-in">
            <div class="stat-icon"><i class="bi bi-star"></i></div>
            <div class="stat-value">{{ $stats['latest_score'] ? number_format($stats['latest_score'],2) : '—' }}</div>
            <div class="stat-label">Latest Review Score</div>
            <div class="stat-change up"><i class="bi bi-bar-chart"></i> Out of 5.00</div>
        </a>
        @endif
    </div>
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('competency.index') }}" class="stat-card animate-in" style="animation-delay:.06s">
            <div class="stat-icon"><i class="bi bi-bullseye"></i></div>
            <div class="stat-value">{{ $stats['open_gaps'] ?? 0 }}</div>
            <div class="stat-label">Open Skill Gaps</div>
            <div class="stat-change {{ ($stats['open_gaps'] ?? 0) > 0 ? 'down' : 'up' }}"><i class="bi bi-bullseye"></i> Below required level</div>
        </a>
    </div>
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('learning.index') }}" class="stat-card animate-in" style="animation-delay:.12s">
            <div class="stat-icon"><i class="bi bi-book"></i></div>
            <div class="stat-value">{{ $stats['courses_active'] ?? 0 }}</div>
            <div class="stat-label">Courses In Progress</div>
            <div class="stat-change up"><i class="bi bi-check2-circle"></i> {{ $stats['courses_completed'] ?? 0 }} completed</div>
        </a>
    </div>
    <div class="col-sm-6 col-xl-3">
        <a href="{{ route('learning.cpd.index') }}" class="stat-card animate-in" style="animation-delay:.18s">
            <div class="stat-icon"><i class="bi bi-clock"></i></div>
            <div class="stat-value">{{ $stats['cpd_hours_year'] ?? 0 }}</div>
            <div class="stat-label">CPD Hours (12 mo)</div>
        </a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-lg-7">
        <div class="hims-card animate-in">
            <div class="card-header"><h5><i class="bi bi-bullseye"></i> My Skill Gaps</h5></div>
            <div class="card-body" style="padding:0">
                <table class="hims-table">
                    <thead><tr><th>Competency</th><th>Required</th><th>Current</th><th>Gap</th><th>Assessed</th></tr></thead>
                    <tbody>
                        @forelse($my_gaps ?? [] as $gap)
                        <tr>
                            <td data-label="Competency"><strong>{{ $gap->competency_name }}</strong></td>
                            <td data-label="Required">{{ $gap->required_proficiency }}/5</td>
                            <td data-label="Current">{{ $gap->current_proficiency }}/5</td>
                            <td data-label="Gap"><span class="gap-chip negative">{{ $gap->gap }}</span></td>
                            <td data-label="Assessed" style="font-size:12px;color:#6b7280">{{ $gap->assessed_date }}</td>
                        </tr>
                        @empty
                        <tr><td colspan="5" class="text-center" style="color:#9ca3af;padding:28px">No open gaps — you meet every assessed requirement ✅</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="hims-card animate-in" style="animation-delay:.06s">
            <div class="card-header">
                <h5><i class="bi bi-journal-bookmark"></i> My Learning</h5>
                <a href="{{ route('learning.index') }}" class="btn-hims btn-hims-ghost btn-sm">Catalogue</a>
            </div>
            <div class="card-body d-flex flex-column gap-3">
                @forelse($my_courses ?? [] as $course)
                <div>
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:5px">
                        <span style="font-size:12.5px;font-weight:600">{{ Str::limit($course->title, 42) }}</span>
                        <span class="hims-badge {{ $course->status === 'completed' ? 'green' : 'yellow' }}">{{ ucfirst(str_replace('_',' ',$course->status)) }}</span>
                    </div>
                    <div style="height:7px;background:#f1f5f9;border-radius:6px;overflow:hidden">
                        <div style="height:100%;width:{{ (int) $course->progress_pct }}%;background:var(--hims-primary);border-radius:6px"></div>
                    </div>
                    <div style="font-size:11px;color:#9ca3af;margin-top:3px">{{ (int) $course->progress_pct }}% · {{ $course->cpd_hours }} CPD hrs</div>
                </div>
                @empty
                <div style="text-align:center;color:#9ca3af;padding:20px">
                    Not enrolled in any courses.
                    <div class="mt-2"><a href="{{ route('learning.index') }}" class="btn-hims btn-hims-primary btn-sm">Browse Courses</a></div>
                </div>
                @endforelse
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-6">
        @if($is_trainee ?? false)
        <div class="hims-card animate-in">
            <div class="card-header"><h5><i class="bi bi-person-video3"></i> My Preceptor / Supervisor</h5></div>
            <div class="card-body" style="font-size:13.5px">
                @if(! empty($preceptor))
                    <div style="font-weight:700;font-size:15px">{{ $preceptor->first_name }} {{ $preceptor->last_name }}</div>
                    <div style="color:#6b7280">{{ $preceptor->position_title ?: 'Supervisor' }}</div>
                    @if($preceptor->email)<div style="margin-top:6px"><a href="mailto:{{ $preceptor->email }}">{{ $preceptor->email }}</a></div>@endif
                    <p style="color:#6b7280;font-size:12.5px;margin:10px 0 0">Your preceptor signs off your skills and records your training completions. Trainees are evaluated through competency checks rather than the annual review cycle.</p>
                @else
                    <p style="color:#9ca3af;margin:0">No preceptor assigned yet — ask the Training Officer or HR.</p>
                @endif
            </div>
        </div>
        @else
        <div class="hims-card animate-in">
            <div class="card-header"><h5><i class="bi bi-clipboard-data"></i> My Reviews</h5></div>
            <div class="card-body" style="padding:0">
                <table class="hims-table">
                    <thead><tr><th>Cycle</th><th>Status</th><th>Score</th></tr></thead>
                    <tbody>
                        @forelse($my_reviews ?? [] as $review)
                        <tr>
                            <td data-label="Cycle">
                                <a href="{{ route('performance.show', $review->review_id) }}" style="font-weight:600;color:var(--hims-primary);text-decoration:none">{{ $review->cycle_name }}</a>
                            </td>
                            @php $rs = \App\Support\ReviewStatus::of($review->status, $review->end_date); @endphp
                            <td data-label="Status"><span class="hims-badge {{ \App\Support\ReviewStatus::badgeClass($rs) }}">{{ \App\Support\ReviewStatus::label($rs) }}</span></td>
                            <td data-label="Score">{{ $review->overall_score ? number_format($review->overall_score,2) : '—' }}</td>
                        </tr>
                        @empty
                        <tr><td colspan="3" class="text-center" style="color:#9ca3af;padding:24px">No reviews yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @endif
    </div>

    <div class="col-lg-6">
        <div class="hims-card animate-in" style="animation-delay:.06s">
            <div class="card-header"><h5>🪪 My Credentials</h5></div>
            <div class="card-body d-flex flex-column gap-2">
                @forelse($my_credentials ?? [] as $cred)
                @php
                    $expired = $cred->expiry_date && $cred->expiry_date < now()->toDateString();
                    $soon    = ! $expired && $cred->expiry_date && $cred->expiry_date <= now()->addDays(30)->toDateString();
                @endphp
                <div style="display:flex;align-items:center;justify-content:space-between;padding:9px 11px;background:{{ $expired ? '#fee2e2' : ($soon ? '#fef3c7' : '#f0fdf4') }};border-radius:8px">
                    <div>
                        <div style="font-size:12.5px;font-weight:600">{{ $cred->credential_type }}</div>
                        <div style="font-size:11px;color:#6b7280">{{ $cred->issuing_body ?? '—' }}</div>
                        <div style="font-size:11px;margin-top:2px">Expires <strong>{{ $cred->expiry_date ?? '—' }}</strong></div>
                    </div>
                    <span class="hims-badge {{ $expired ? 'red' : ($soon ? 'yellow' : 'green') }}">
                        {{ $expired ? 'Expired' : ($soon ? 'Soon' : 'Valid') }}
                    </span>
                </div>
                @empty
                <div style="text-align:center;color:#9ca3af;padding:20px">No credentials on record.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>

@if(($upcoming_sessions ?? collect())->isNotEmpty())
<div class="hims-card animate-in mt-3" style="border:1px solid #059669;box-shadow:0 4px 12px rgba(5,150,105,0.06)">
    <div class="card-header d-flex justify-content-between align-items-center" style="background:#f0fdf4">
        <div>
            <h5 style="color:#065f46;margin:0"><i class="bi bi-calendar-check-fill text-success"></i> Training Sessions to Attend</h5>
            <small style="color:#047857">Scheduled hospital training sessions you are required or eligible to attend</small>
        </div>
        <a href="{{ route('training.index') }}" class="btn-hims btn-hims-ghost btn-sm" style="color:#065f46;border-color:#a7f3d0">View Training Schedule &rarr;</a>
    </div>
    <div class="card-body" style="padding:0">
        <table class="hims-table">
            <thead><tr><th>Session</th><th>Date &amp; Time</th><th>Venue</th><th>CPD</th><th>Action</th></tr></thead>
            <tbody>
                @foreach($upcoming_sessions as $session)
                <tr>
                    <td data-label="Session">
                        <strong>{{ $session->title }}</strong>
                        <div style="font-size:11px;color:#6b7280">{{ $session->session_code ?? '' }}</div>
                    </td>
                    <td data-label="Date & Time" style="font-size:12.5px">
                        <strong>{{ \Carbon\Carbon::parse($session->session_date)->format('M d, Y') }}</strong><br>
                        <span style="color:#6b7280">{{ $session->start_time ?? '' }} – {{ $session->end_time ?? '' }}</span>
                    </td>
                    <td data-label="Venue">{{ $session->venue_name ?? 'Hospital Main' }}</td>
                    <td data-label="CPD"><span class="hims-badge blue">{{ $session->cpd_hours }} hrs</span></td>
                    <td data-label="Action"><a href="{{ route('training.sessions.show', $session->session_id) }}" class="btn-hims btn-hims-primary btn-sm"><i class="bi bi-eye"></i> View Session</a></td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
@endif
