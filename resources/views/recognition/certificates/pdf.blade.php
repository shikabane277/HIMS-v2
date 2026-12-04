<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $cert->title }} — {{ $cert->certificate_code }}</title>
    <style>
        @page { size: A4 landscape; margin: 12mm; }
        body {
            font-family: DejaVu Sans, sans-serif;
            color: #111827;
            margin: 0;
            padding: 0;
        }
        .outer {
            border: 3px solid {{ $cert->accent_color ?: '#00a86b' }};
            padding: 6px;
        }
        .inner {
            border: 1px solid #cbd5e1;
            padding: 28px 40px;
            text-align: center;
            position: relative;
        }
        .org {
            font-size: 11px;
            font-weight: bold;
            letter-spacing: 2px;
            text-transform: uppercase;
            color: #475569;
        }
        .org-sub {
            font-size: 10px;
            color: #6b7280;
            margin-top: 3px;
        }
        .title {
            font-family: DejaVu Serif, serif;
            font-size: 30px;
            font-weight: bold;
            color: #111827;
            margin-top: 22px;
            letter-spacing: 1px;
        }
        .presented {
            font-size: 12px;
            font-style: italic;
            color: #6b7280;
            margin-top: 14px;
        }
        .recipient {
            font-family: DejaVu Serif, serif;
            font-size: 34px;
            font-weight: bold;
            color: {{ $cert->accent_color ?: '#00a86b' }};
            margin: 12px auto 6px;
            padding-bottom: 6px;
            border-bottom: 2px solid {{ $cert->accent_color ?: '#00a86b' }};
            display: inline-block;
        }
        .role {
            font-size: 12px;
            color: #475569;
            margin-top: 4px;
        }
        .subtitle {
            font-size: 16px;
            font-weight: bold;
            color: #111827;
            margin-top: 20px;
        }
        .desc {
            font-size: 12.5px;
            line-height: 1.55;
            color: #334155;
            margin: 12px auto 0;
            width: 82%;
        }
        .revoked {
            border: 4px solid #dc2626;
            color: #dc2626;
            font-size: 28px;
            font-weight: bold;
            letter-spacing: 3px;
            padding: 6px 20px;
            display: inline-block;
            margin-top: 10px;
        }
        table.footer {
            width: 100%;
            margin-top: 42px;
            border-collapse: collapse;
        }
        table.footer td {
            width: 33.33%;
            text-align: center;
            vertical-align: bottom;
            padding: 0 12px;
        }
        .sig-line {
            border-top: 1px solid #94a3b8;
            width: 78%;
            margin: 0 auto 6px;
        }
        .sig-who {
            font-size: 12px;
            font-weight: bold;
            color: #111827;
        }
        .sig-what {
            font-size: 10px;
            color: #6b7280;
        }
        .code-label {
            font-size: 10px;
            color: #6b7280;
        }
        .code-val {
            font-family: DejaVu Sans Mono, monospace;
            font-size: 12px;
            font-weight: bold;
            color: #111827;
            margin-top: 2px;
        }
    </style>
</head>
<body>
    <div class="outer">
        <div class="inner">
            <div class="org">Hospital Information &amp; Management System</div>
            <div class="org-sub">Human Resources &middot; Performance &amp; Development (HR3)</div>

            @if($cert->status !== 'issued')
                <div class="revoked">REVOKED</div>
            @endif

            <div class="title">{{ $cert->title }}</div>
            <div class="presented">This certificate is proudly presented to</div>

            <div>
                <span class="recipient">{{ $cert->first_name }} {{ $cert->last_name }}</span>
            </div>
            <div class="role">
                {{ $cert->position_title ?: 'Hospital Staff' }}{{ $cert->department_name ? ' · '.$cert->department_name : '' }}
            </div>

            @if($cert->subtitle)
                <div class="subtitle">{{ $cert->subtitle }}</div>
            @endif
            @if($cert->description)
                <div class="desc">{{ $cert->description }}</div>
            @endif

            <table class="footer">
                <tr>
                    <td>
                        <div class="sig-line"></div>
                        <div class="sig-who">{{ $cert->issued_by_name ?: 'Human Resources Director' }}</div>
                        <div class="sig-what">{{ $cert->issued_by_title ?: 'Hospital Administration' }}</div>
                    </td>
                    <td>
                        <div class="code-label">Certificate Code</div>
                        <div class="code-val">{{ $cert->certificate_code }}</div>
                    </td>
                    <td>
                        <div class="sig-line"></div>
                        <div class="sig-who">{{ \Carbon\Carbon::parse($cert->issued_date)->format('F j, Y') }}</div>
                        <div class="sig-what">Date of Issue</div>
                    </td>
                </tr>
            </table>
        </div>
    </div>
</body>
</html>
