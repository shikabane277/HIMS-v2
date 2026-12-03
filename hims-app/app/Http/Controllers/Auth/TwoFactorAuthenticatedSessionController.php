<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TwoFactorService;
use App\Support\TotpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorAuthenticatedSessionController extends Controller
{
    /**
     * Show the two-factor authentication challenge view.
     */
    public function create(Request $request): View|RedirectResponse
    {
        if (! $request->session()->has('login.id')) {
            return redirect()->route('login');
        }

        $user = User::find($request->session()->get('login.id'));
        if (! $user) {
            $request->session()->forget(['login.id', 'login.remember']);

            return redirect()->route('login');
        }

        $expiresAt = $user->two_factor_expires_at
            ? \Illuminate\Support\Carbon::parse($user->two_factor_expires_at)
            : null;
        $expiresInSeconds = $expiresAt
            ? max(0, (int) now()->diffInSeconds($expiresAt, false))
            : null;

        return view('auth.two-factor', [
            'maskedEmail' => TwoFactorService::maskEmail($user->email),
            'expiresInSeconds' => $expiresInSeconds,
        ]);
    }

    /**
     * Verify the two-factor authentication code.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        if (! $request->session()->has('login.id')) {
            return redirect()->route('login');
        }

        $user = User::find($request->session()->get('login.id'));
        if (! $user) {
            $request->session()->forget(['login.id', 'login.remember']);

            return redirect()->route('login');
        }

        $throttleKey = '2fa|'.$user->id.'|'.$request->ip();
        $userThrottleKey = '2fa|'.$user->id;

        if (RateLimiter::tooManyAttempts($throttleKey, 5) || RateLimiter::tooManyAttempts($userThrottleKey, 10)) {
            $seconds = max(RateLimiter::availableIn($throttleKey), RateLimiter::availableIn($userThrottleKey));

            throw ValidationException::withMessages([
                'code' => "Too many invalid verification attempts. Please wait {$seconds} seconds before trying again.",
            ]);
        }

        $inputCode = trim((string) $request->input('code'));

        $totpService = app(TotpService::class);
        $plainTotpSecret = null;
        if (! empty($user->totp_secret)) {
            try {
                $plainTotpSecret = Crypt::decryptString($user->totp_secret);
            } catch (\Throwable) {
                $plainTotpSecret = $user->totp_secret;
            }
        }
        $matchedSlice = $plainTotpSecret
            ? $totpService->verifyWithCounter($plainTotpSecret, $inputCode, $user->totp_consumed_counter)
            : null;
        $isTotpValid = $matchedSlice !== null;
        $isEmailValid = ! empty($user->two_factor_code) && $user->two_factor_expires_at && now()->lte($user->two_factor_expires_at) && hash_equals($user->two_factor_code, hash('sha256', $inputCode));

        if (! $isTotpValid && ! $isEmailValid) {
            RateLimiter::hit($throttleKey, 600);
            RateLimiter::hit($userThrottleKey, 600);

            if ($user->two_factor_expires_at && now()->gt($user->two_factor_expires_at) && empty($user->totp_secret)) {
                throw ValidationException::withMessages([
                    'code' => 'The verification code has expired. Please click "Resend Code" to receive a new one.',
                ]);
            }

            throw ValidationException::withMessages([
                'code' => 'The verification code is incorrect or expired. Enter the 6-character code from your email or the 6-digit code from your authenticator app.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        RateLimiter::clear($userThrottleKey);

        if ($isTotpValid && $matchedSlice !== null) {
            $user->totp_consumed_counter = $matchedSlice;
            $user->save();
        }

        $user->resetTwoFactorCode();

        $request->session()->forget(['login.id', 'login.remember', 'login.remember_device']);

        Auth::login($user, false);
        $request->session()->regenerate();
        $request->session()->put('hims_last_activity', time());

        /*
         * No trusted-device cookie is issued. Every login completes the second
         * factor; see the note in AuthenticatedSessionController::store().
         */
        return $user->must_change_password
            ? redirect()->route('profile.edit')->with('warning', 'Please change your temporary password before proceeding.')
            : redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Resend a fresh 6-character two-factor code.
     */
    public function resend(Request $request): RedirectResponse
    {
        if (! $request->session()->has('login.id')) {
            return redirect()->route('login');
        }

        $user = User::find($request->session()->get('login.id'));
        if (! $user) {
            $request->session()->forget(['login.id', 'login.remember']);

            return redirect()->route('login');
        }

        $resendThrottleKey = '2fa-resend|'.$user->id;
        if (RateLimiter::tooManyAttempts($resendThrottleKey, 1)) {
            $seconds = RateLimiter::availableIn($resendThrottleKey);

            return back()->withErrors([
                'code' => "Please wait {$seconds} seconds before requesting a new code.",
            ]);
        }

        RateLimiter::hit($resendThrottleKey, 30);

        $code = TwoFactorService::generateCode();
        $user->update([
            'two_factor_code' => hash('sha256', $code),
            'two_factor_expires_at' => now()->addMinutes(5),
        ]);

        $sent = TwoFactorService::sendCode($user, $code);

        /*
         * A failed resend must not become a way to read the code off the screen.
         * It reports the delivery failure and nothing else — the challenge stays
         * up and the visitor can try again. The previous version flashed the code
         * itself whenever mail failed outside local.
         */
        if (! $sent) {
            Log::warning('2FA resend delivery failed — no code shown', ['user_id' => $user->id]);

            return back()->withErrors([
                'code' => 'We could not send a new code. Check your connection and try again, or contact IT support.',
            ]);
        }

        return back()->with('status', 'A new verification code has been sent to your email.');
    }

    /**
     * Cancel the two-factor authentication challenge and return to login.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->session()->forget(['login.id', 'login.remember']);

        return redirect()->route('login');
    }
}
