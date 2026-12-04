<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $cert->title }} — {{ $cert->first_name }} {{ $cert->last_name }}</title>
    @include('partials.favicon')
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@600;700;800&family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root { --c: {{ $cert->accent_color ?: '#00a86b' }}; --ink: #111827; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Poppins', system-ui, sans-serif; background: #f6f8fb; color: #24313f; display: flex; flex-direction: column; align-items: center; padding: 28px 16px; min-height: 100vh; }
        .bar { width: 100%; max-width: 1020px; display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 18px; flex-wrap: wrap; }
        .verify { display: flex; align-items: center; gap: 10px; font-size: 13.5px; font-weight: 600; padding: 10px 14px; border-radius: 10px; }
        .verify.ok { background: #e7f7f0; color: #007a4d; border: 1px solid #c5efdc; }
        .verify.bad { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        .btns { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 9px 15px; border-radius: 10px; font-weight: 600; font-size: 13px; border: 1px solid #d1d5db; background: #fff; color: #111827; text-decoration: none; cursor: pointer; }
        .btn.primary { background: #00a86b; border-color: #00a86b; color: #fff; }
        .btn.primary:hover { background: #008f5b; }
        .cert { width: 100%; max-width: 1020px; aspect-ratio: 1.414 / 1; background: #fff; position: relative; padding: 5.5% 7%; box-shadow: 0 20px 50px rgba(15,23,42,.12); border: 1px solid #e5e7eb; display: flex; flex-direction: column; align-items: center; text-align: center; overflow: hidden; }
        .cert::before { content: ''; position: absolute; inset: 14px; border: 2px solid color-mix(in srgb, var(--c) 65%, #fff); pointer-events: none; }
        .cert::after { content: ''; position: absolute; inset: 22px; border: 1px solid color-mix(in srgb, var(--c) 30%, #fff); pointer-events: none; }
        .org { font-weight: 700; letter-spacing: .16em; text-transform: uppercase; font-size: clamp(9px, 1.15vw, 13px); color: #475569; }
        .org-sub { font-size: clamp(8px, .95vw, 11.5px); color: #6b7280; margin-top: 3px; }
        .title { font-family: 'Cinzel', serif; font-weight: 800; font-size: clamp(20px, 3.4vw, 38px); color: var(--ink); margin-top: 4%; letter-spacing: .04em; }
        .presented { font-size: clamp(10px, 1.25vw, 14px); color: #6b7280; margin-top: 2%; font-style: italic; }
        .name { font-family: 'Cinzel', serif; font-weight: 700; font-size: clamp(22px, 4vw, 46px); color: var(--c); margin-top: 1.5%; border-bottom: 2px solid color-mix(in srgb, var(--c) 35%, #fff); padding: 0 24px 6px; }
        .role { font-size: clamp(10px, 1.15vw, 13.5px); color: #475569; margin-top: 1%; }
        .subtitle { font-weight: 700; font-size: clamp(13px, 1.7vw, 20px); color: var(--ink); margin-top: 3%; }
        .body { font-size: clamp(10px, 1.25vw, 14.5px); line-height: 1.65; color: #334155; margin-top: 2%; max-width: 78%; }
        .foot { margin-top: auto; width: 100%; display: grid; grid-template-columns: 1fr auto 1fr; align-items: end; gap: 20px; }
        .sign { text-align: center; }
        .sign .line { border-top: 1px solid #94a3b8; margin: 0 auto 6px; width: 80%; }
        .sign .who { font-weight: 700; font-size: clamp(9px, 1.15vw, 13px); color: #111827; }
        .sign .what { font-size: clamp(8px, 1vw, 11.5px); color: #6b7280; }
        .code { font-size: clamp(8px, .95vw, 11px); color: #6b7280; text-align: center; }
        .code strong { display: block; font-family: ui-monospace, monospace; color: #111827; font-size: clamp(9px, 1.05vw, 12.5px); }
        .revoked-stamp { position: absolute; top: 42%; left: 50%; transform: translate(-50%, -50%) rotate(-18deg); border: 6px solid #dc2626; color: #dc2626; font-family: 'Cinzel', serif; font-weight: 800; font-size: clamp(30px, 6vw, 72px); padding: 6px 28px; opacity: .8; letter-spacing: .1em; }
        @media print {
            body { background: #fff; padding: 0; }
            .bar { display: none !important; }
            .cert { box-shadow: none; max-width: none; width: 297mm; height: 210mm; aspect-ratio: auto; }
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>
    <div class="bar">
        @if($cert->status === 'issued')
            <div class="verify ok"><i class="bi bi-patch-check-fill"></i> Issued on {{ \Carbon\Carbon::parse($cert->issued_date)->format('F j, Y') }} · {{ $cert->certificate_code }}</div>
        @else
            <div class="verify bad"><i class="bi bi-x-octagon-fill"></i> Revoked{{ $cert->revoked_at ? ' on '.\Carbon\Carbon::parse($cert->revoked_at)->format('F j, Y') : '' }}{{ $cert->revoked_reason ? ' — '.$cert->revoked_reason : '' }}</div>
        @endif
        <div class="btns">
            <a class="btn" href="{{ route('recognition.certificates.index') }}"><i class="bi bi-arrow-left"></i> Back to Certificates</a>
            <a class="btn primary" href="{{ route('recognition.certificates.pdf', $cert->certificate_code) }}"><i class="bi bi-file-earmark-pdf"></i> Download PDF</a>
            <button class="btn" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
        </div>
    </div>

    <main class="cert">
        @if($cert->status !== 'issued')<div class="revoked-stamp">REVOKED</div>@endif
        <div class="org">Hospital Information &amp; Management System</div>
        <div class="org-sub">Human Resources · Performance &amp; Development (HR3)</div>

        <div class="title">{{ $cert->title }}</div>
        <div class="presented">This certificate is proudly presented to</div>
        <div class="name">{{ $cert->first_name }} {{ $cert->last_name }}</div>
        <div class="role">{{ $cert->position_title ?: 'Hospital Staff' }}{{ $cert->department_name ? ' · '.$cert->department_name : '' }}</div>

        @if($cert->subtitle)
            <div class="subtitle">{{ $cert->subtitle }}</div>
        @endif
        @if($cert->description)
            <p class="body">{{ $cert->description }}</p>
        @endif

        <div class="foot">
            <div class="sign">
                <div class="line"></div>
                <div class="who">{{ $cert->issued_by_name ?: 'Human Resources Director' }}</div>
                <div class="what">{{ $cert->issued_by_title ?: 'Hospital Administration' }}</div>
            </div>
            <div class="code">
                Certificate ID
                <strong>{{ $cert->certificate_code }}</strong>
            </div>
            <div class="sign">
                <div class="line"></div>
                <div class="who">{{ \Carbon\Carbon::parse($cert->issued_date)->format('F j, Y') }}</div>
                <div class="what">Date of Issue</div>
            </div>
        </div>
    </main>
</body>
</html>
