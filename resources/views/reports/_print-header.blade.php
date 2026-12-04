<div class="print-only print-report-header">
    <div class="print-report-top">
        <div>
            <div class="print-org-label">HIMS · Performance &amp; Development (HR3)</div>
            <h1 class="print-report-title">{{ $title }}</h1>
            @if(! empty($subtitle))
                <p class="print-report-subtitle">{{ $subtitle }}</p>
            @endif
        </div>
        <div class="print-report-meta">
            <div><strong>Generated:</strong> {{ now()->format('M d, Y · h:i A') }}</div>
            @if(auth()->check())
                <div><strong>Prepared by:</strong> {{ auth()->user()->name }}</div>
            @endif
            @if(! empty($reference))
                <div><strong>Reference:</strong> {{ $reference }}</div>
            @endif
        </div>
    </div>
    @if(! empty($filters) && count($filters) > 0)
        <div class="print-report-filters">
            @foreach($filters as $label => $value)
                <span><strong>{{ $label }}:</strong> {{ $value }}</span>
            @endforeach
        </div>
    @endif
</div>
