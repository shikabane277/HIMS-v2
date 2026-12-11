@extends('layouts.hims')
@section('title', 'Integrations')
@section('page-title', 'Integrations')
@section('breadcrumb', 'HIMS / System Administration / Integrations')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4" style="flex-wrap:wrap;gap:12px">
    <div>
        <h2 style="font-size:20px;font-weight:700;margin:0">AI &amp; Platform Integrations</h2>
        <p style="color:#6b7280;font-size:13px;margin:4px 0 0">Monitor AI provider resilience (Gemini / OpenAI / Anthropic / Compatible) and manage data-sharing guardrails.</p>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('settings.system-administration') }}" class="btn-hims btn-hims-ghost"><i class="bi bi-arrow-left"></i> System Administration</a>
        <form method="POST" action="{{ route('integrations.gemini.test') }}" style="display:inline">
            @csrf
            <button type="submit" class="btn-hims btn-hims-primary">
                <i class="bi bi-lightning-charge-fill"></i> Test Active AI ({{ strtoupper($activeProvider) }})
            </button>
        </form>
    </div>
</div>

@if(session('success'))
    <div class="hims-alert success mb-3" data-auto-dismiss><i class="bi bi-check-circle-fill"></i> {{ session('success') }}</div>
@endif
@if(session('error'))
    <div class="hims-alert error mb-3" data-auto-dismiss><i class="bi bi-exclamation-circle-fill"></i> {{ session('error') }}</div>
@endif

<div class="hims-card mb-4">
    <div class="card-header">
        <h5><i class="bi bi-cpu text-primary-hims"></i> Configured AI Providers</h5>
        <span class="hims-badge blue">Active: {{ strtoupper($activeProvider) }}</span>
    </div>
    <div class="card-body" style="padding:0">
        <table class="hims-table">
            <thead>
                <tr>
                    <th>Provider</th>
                    <th>Primary Model</th>
                    <th>Fallback Models</th>
                    <th>API Key</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($providers as $key => $provider)
                <tr>
                    <td data-label="Provider">
                        <strong>{{ $provider['name'] }}</strong>
                        @if($provider['is_active'])
                            <span class="hims-badge green" style="margin-left:6px">Active</span>
                        @endif
                    </td>
                    <td data-label="Primary Model"><code>{{ $provider['model'] ?: '—' }}</code></td>
                    <td data-label="Fallback Models" style="font-size:12px;color:#6b7280">
                        {{ ! empty($provider['fallback_models']) ? implode(', ', $provider['fallback_models']) : 'None' }}
                    </td>
                    <td data-label="API Key"><code>{{ $provider['masked_key'] }}</code></td>
                    <td data-label="Status">
                        <span class="hims-badge {{ $provider['configured'] ? 'green' : 'gray' }}">
                            {{ $provider['configured'] ? 'Key Configured' : 'Unconfigured' }}
                        </span>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<div class="hims-card" style="padding:22px">
    <h3 style="font-size:16px;font-weight:700;margin:0 0 8px"><i class="bi bi-shield-check text-primary-hims"></i> AI Data-Sharing &amp; Privacy Guardrails</h3>
    <p style="font-size:12.5px;color:#64748b;margin-bottom:14px">Employee personal records remain strictly blocked by <code>AiAccessPolicy</code> regardless of provider settings.</p>
    <form method="POST" action="{{ route('integrations.ai-settings.update') }}">
        @csrf
        @method('PATCH')
        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <label style="display:flex;align-items:flex-start;gap:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px;cursor:pointer">
                    <input type="hidden" name="ai_include_comments" value="0">
                    <input type="checkbox" name="ai_include_comments" value="1" @checked($aiIncludeComments) style="width:16px;height:16px;accent-color:var(--hims-primary);margin-top:2px">
                    <span>
                        <strong style="display:block;font-size:13px">Include Qualitative Comments</strong>
                        <span style="font-size:12px;color:#64748b">Allow strengths/improvement text in AI gap analysis.</span>
                    </span>
                </label>
            </div>
            <div class="col-md-6">
                <label style="display:flex;align-items:flex-start;gap:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px;cursor:pointer">
                    <input type="hidden" name="ai_redact_names" value="0">
                    <input type="checkbox" name="ai_redact_names" value="1" @checked($aiRedactNames) style="width:16px;height:16px;accent-color:var(--hims-primary);margin-top:2px">
                    <span>
                        <strong style="display:block;font-size:13px">Redact Staff &amp; Patient Names</strong>
                        <span style="font-size:12px;color:#64748b">Replace names with pseudonyms before leaving HIMS.</span>
                    </span>
                </label>
            </div>
        </div>
        <button type="submit" class="btn-hims btn-hims-primary" style="font-size:13px;padding:8px 16px">
            <i class="bi bi-save"></i> Save AI Settings
        </button>
    </form>
</div>
@endsection
