<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Two-Factor Authentication — HIMS Performance & Development</title>
    @include('partials.security-protect')
    @include('partials.favicon')
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    @include('partials.app-css')
    <style>
        .auth-bg-circles {
            position: absolute; inset: 0; overflow: hidden; pointer-events: none;
        }
        .auth-bg-circles span {
            position: absolute; border-radius: 50%;
            background: rgba(255,255,255,.04); animation: floatUp 12s infinite ease-in-out;
        }
        .auth-bg-circles span:nth-child(1) { width:300px;height:300px;top:-80px;left:-80px;animation-delay:0s; }
        .auth-bg-circles span:nth-child(2) { width:200px;height:200px;bottom:60px;right:40px;animation-delay:3s; }
        .auth-bg-circles span:nth-child(3) { width:150px;height:150px;top:40%;left:30%;animation-delay:6s; }
        @keyframes floatUp {
            0%,100% { transform: translateY(0) scale(1); }
            50% { transform: translateY(-20px) scale(1.05); }
        }
        .form-group { margin-bottom: 20px; }
        .code-input {
            width: 100%;
            letter-spacing: 10px;
            font-size: 26px;
            text-align: center;
            font-family: 'SFMono-Regular', Consolas, 'Liberation Mono', Menlo, Courier, monospace;
            font-weight: 700;
            padding: 14px 12px;
            border-radius: 8px;
            border: 2px solid #cbd5e1;
            background: #f8fafc;
            color: #0f172a;
            box-sizing: border-box;
            outline: none;
            transition: border-color .2s, box-shadow .2s;
            text-transform: none;
        }
        .code-input:focus {
            border-color: var(--hims-primary);
            box-shadow: 0 0 0 3px rgba(13, 148, 136, 0.15);
            background: #ffffff;
        }
        .case-notice {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            background: #fffbeb;
            border: 1px solid #fde68a;
            border-radius: 8px;
            padding: 12px 14px;
            margin-bottom: 20px;
            font-size: 13px;
            color: #92400e;
            line-height: 1.5;
        }
        .case-notice i {
            color: #d97706;
            font-size: 18px;
            flex-shrink: 0;
            margin-top: 1px;
        }
        .divider { display:flex;align-items:center;gap:12px;margin:22px 0;color:#d1d5db;font-size:12px; }
        .divider::before,.divider::after { content:'';flex:1;height:1px;background:#e5e7eb; }
        .otp-timer {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 9px 14px;
            border-radius: 8px;
            margin-bottom: 16px;
            font-size: 13px;
            font-weight: 600;
            background: #f0fdfa;
            border: 1px solid #99f6e4;
            color: #0f766e;
            transition: background-color .2s, border-color .2s, color .2s;
        }
        .otp-timer.warning {
            background: #fffbeb;
            border-color: #fde68a;
            color: #92400e;
        }
        .otp-timer.expired {
            background: #fef2f2;
            border-color: #fecaca;
            color: #b91c1c;
        }
        .otp-timer-value {
            font-family: 'SFMono-Regular', Consolas, 'Liberation Mono', Menlo, Courier, monospace;
            font-variant-numeric: tabular-nums;
            font-weight: 700;
        }
    </style>
</head>
<body>
<div class="auth-wrapper">
    <div class="auth-bg-circles">
        <span></span><span></span><span></span>
    </div>

    <div class="auth-card" style="animation:fadeInUp .4s ease forwards">
        <div class="auth-logo">
            <div class="logo-icon" style="background: linear-gradient(135deg, #0d9488 0%, #0284c7 100%)">
                <i class="bi bi-shield-lock-fill text-white" style="font-size:28px"></i>
            </div>
            <h1>Two-Factor Authentication</h1>
            <p>Identity Verification Required</p>
        </div>

        <p style="font-size:13px;color:var(--hims-gray);margin:0 0 16px;line-height:1.6;text-align:center">
            Enter the 6-character code sent to <strong style="color:var(--hims-dark)">{{ $maskedEmail }}</strong>,<br>
            or generate a 6-digit code from your <strong>Authenticator App</strong> (TOTP).
        </p>

        <div class="case-notice">
            <i class="bi bi-exclamation-triangle-fill"></i>
            <div>
                <strong>Case-Sensitive Verification</strong><br>
                The 6-character code must be entered with exact <strong>uppercase</strong> and <strong>lowercase</strong> characters.
            </div>
        </div>

        @if(isset($expiresInSeconds) && $expiresInSeconds !== null)
            <div
                id="otp-countdown"
                class="otp-timer {{ $expiresInSeconds <= 0 ? 'expired' : ($expiresInSeconds <= 60 ? 'warning' : '') }}"
                data-seconds="{{ (int) $expiresInSeconds }}"
                role="status"
                aria-live="polite"
            >
                <i class="bi {{ $expiresInSeconds <= 0 ? 'bi-clock-history' : 'bi-hourglass-split' }}" id="otp-countdown-icon"></i>
                <span id="otp-countdown-text">
                    @if($expiresInSeconds > 0)
                        Code expires in <span class="otp-timer-value" id="otp-countdown-value">{{ sprintf('%02d:%02d', intdiv((int) $expiresInSeconds, 60), (int) $expiresInSeconds % 60) }}</span>
                    @else
                        This verification code has expired. Click <strong>Resend Code</strong> for a new one.
                    @endif
                </span>
            </div>
        @endif

        @if(session('status'))
            <div class="hims-alert success" data-auto-dismiss style="margin-bottom:16px">
                <i class="bi bi-check-circle-fill"></i> {{ session('status') }}
            </div>
        @endif

        {{--
            There is deliberately no `dev_code_notice` block here.

            The challenge page used to be able to render the verification code on
            screen when mail delivery failed, which turned a misconfigured SMTP
            server into a way past the second factor. The code only ever appears in
            the user's mailbox now, and a delivery failure is reported as a delivery
            failure.
        --}}

        @if($errors->any())
            <div class="hims-alert error" style="margin-bottom:16px">
                <i class="bi bi-exclamation-circle-fill"></i> {{ $errors->first() }}
            </div>
        @endif

        <form method="POST" action="{{ route('two-factor.verify') }}">
            @csrf
            <div class="form-group">
                <label class="hims-label" for="code" style="text-align:center;display:block;margin-bottom:8px">
                    <i class="bi bi-key"></i> Enter 6-Character Code
                </label>
                <input
                    type="text"
                    id="code"
                    name="code"
                    class="code-input"
                    maxlength="6"
                    placeholder="••••••"
                    value="{{ old('code') }}"
                    required
                    autofocus
                    autocomplete="one-time-code"
                    spellcheck="false"
                    autocapitalize="none"
                >
            </div>

            <button type="submit" class="btn-hims btn-hims-primary" style="width:100%;justify-content:center;padding:12px;font-size:15px">
                <i class="bi bi-shield-check"></i> Verify & Sign In
            </button>
        </form>

        <div style="display:flex;justify-content:space-between;align-items:center;margin-top:18px;font-size:13px">
            <form method="POST" action="{{ route('two-factor.resend') }}">
                @csrf
                <button type="submit" style="background:none;border:none;color:var(--hims-primary);cursor:pointer;font-size:13px;font-weight:600;padding:0;display:inline-flex;align-items:center;gap:4px">
                    <i class="bi bi-arrow-clockwise"></i> Resend Code
                </button>
            </form>

            <a href="{{ route('two-factor.cancel') }}" style="color:#6b7280;text-decoration:none;font-weight:500;display:inline-flex;align-items:center;gap:4px">
                <i class="bi bi-arrow-left"></i> Back to Sign In
            </a>
        </div>

        <div class="divider">Hospital Security Policy</div>

        <div style="text-align:center">
            <p style="font-size:12px;color:#94a3b8;margin:0">
                <i class="bi bi-shield-shaded" style="color:var(--hims-primary)"></i>
                Codes expire after 5 minutes · Attempt-limited protection
            </p>
        </div>
    </div>
</div>
<script>
    (function () {
        const box = document.getElementById('otp-countdown');
        if (!box) return;

        const initialSeconds = parseInt(box.dataset.seconds || '0', 10);
        if (!Number.isFinite(initialSeconds) || initialSeconds <= 0) return;

        const deadline = Date.now() + initialSeconds * 1000;
        const icon = document.getElementById('otp-countdown-icon');
        const text = document.getElementById('otp-countdown-text');

        function formatTime(totalSeconds) {
            const mins = Math.floor(totalSeconds / 60);
            const secs = totalSeconds % 60;
            return String(mins).padStart(2, '0') + ':' + String(secs).padStart(2, '0');
        }

        function tick() {
            const remaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));

            if (remaining <= 0) {
                box.classList.remove('warning');
                box.classList.add('expired');
                if (icon) icon.className = 'bi bi-clock-history';
                if (text) {
                    text.innerHTML = 'This verification code has expired. Click <strong>Resend Code</strong> for a new one.';
                }
                clearInterval(timer);
                return;
            }

            box.classList.toggle('warning', remaining <= 60);
            const valueEl = document.getElementById('otp-countdown-value');
            if (valueEl) {
                valueEl.textContent = formatTime(remaining);
            } else if (text) {
                text.innerHTML = 'Code expires in <span class="otp-timer-value" id="otp-countdown-value">' + formatTime(remaining) + '</span>';
            }
        }

        tick();
        const timer = setInterval(tick, 1000);
    })();
</script>
</body>
</html>
