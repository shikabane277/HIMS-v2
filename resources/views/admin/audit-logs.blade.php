@extends('layouts.hims')
@section('title', 'Audit Logs')
@section('page-title', 'Audit Logs')
@section('breadcrumb', 'HIMS / System Administration / Audit Logs')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4" style="flex-wrap:wrap;gap:12px">
    <div>
        <h2 style="font-size:20px;font-weight:700;margin:0">Immutable Audit Logs</h2>
        <p style="color:#6b7280;font-size:13px;margin:4px 0 0">
            SHA-256 chained audit trail of write requests and security events.
            @if($chainHead)
                Chain head: <code>{{ \Illuminate\Support\Str::limit($chainHead, 28) }}</code>
            @endif
        </p>
    </div>
    <div class="d-flex gap-2">
        @can('system.manage')
            <a href="{{ route('audit-logs.export', request()->query()) }}" class="btn-hims btn-hims-primary">
                <i class="bi bi-download"></i> Export CSV
            </a>
        @endcan
    </div>
</div>

<div class="hims-card mb-4" style="padding:16px">
    <form method="GET" action="{{ route('audit-logs.index') }}" class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="hims-label" style="font-size:12px">Search</label>
            <input type="text" name="search" class="hims-input" value="{{ request('search') }}" placeholder="Action, resource ID, user...">
        </div>
        <div class="col-md-2">
            <label class="hims-label" style="font-size:12px">Action</label>
            <select name="action" class="hims-input hims-select">
                <option value="">All Actions</option>
                @foreach($actions as $act)
                    <option value="{{ $act }}" @selected(request('action') === $act)>{{ $act }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label class="hims-label" style="font-size:12px">Resource</label>
            <select name="resource_type" class="hims-input hims-select">
                <option value="">All Resources</option>
                @foreach($resourceTypes as $rt)
                    <option value="{{ $rt }}" @selected(request('resource_type') === $rt)>{{ $rt }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label class="hims-label" style="font-size:12px">From</label>
            <input type="date" name="from" class="hims-input" value="{{ request('from') }}">
        </div>
        <div class="col-md-2">
            <label class="hims-label" style="font-size:12px">To</label>
            <input type="date" name="to" class="hims-input" value="{{ request('to') }}">
        </div>
        <div class="col-md-1 d-flex gap-1">
            <button type="submit" class="btn-hims btn-hims-primary" style="width:100%"><i class="bi bi-funnel"></i></button>
        </div>
    </form>
</div>

<div class="hims-card">
    <div class="card-body" style="padding:0">
        <table class="hims-table">
            <thead>
                <tr>
                    <th>Seq</th>
                    <th>Timestamp</th>
                    <th>Actor</th>
                    <th>Action</th>
                    <th>Resource</th>
                    <th>IP Address</th>
                </tr>
            </thead>
            <tbody>
                @forelse($logs as $log)
                <tr>
                    <td data-label="Seq" style="font-family:monospace;font-size:12px">{{ $log->chain_seq ?? '—' }}</td>
                    <td data-label="Timestamp" style="font-size:12px;color:#6b7280">{{ $log->timestamp }}</td>
                    <td data-label="Actor">
                        <div style="font-weight:600;font-size:13px">{{ $log->actor_name ?? 'System' }}</div>
                        @if($log->actor_email)
                            <div style="font-size:11px;color:#9ca3af">{{ $log->actor_email }}</div>
                        @endif
                    </td>
                    <td data-label="Action"><span class="hims-badge blue">{{ $log->action }}</span></td>
                    <td data-label="Resource" style="font-size:12px">
                        <code>{{ $log->resource_type }}</code>
                        @if($log->resource_id)
                            <div style="font-size:11px;color:#9ca3af">{{ $log->resource_id }}</div>
                        @endif
                    </td>
                    <td data-label="IP Address" style="font-family:monospace;font-size:12px;color:#6b7280">{{ $log->ip_address ?? '—' }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="6" class="text-center" style="padding:40px;color:#9ca3af">
                        No audit log entries match the selected filters.
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($logs->hasPages())
    <div style="padding:16px 22px;border-top:1px solid var(--hims-border)">
        {{ $logs->links() }}
    </div>
    @endif
</div>
@endsection
