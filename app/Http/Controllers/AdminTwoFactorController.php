<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\AccountStatus;
use App\Support\AuditTrail;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AdminTwoFactorController extends Controller
{
    /**
     * Reset a user's two-factor authentication state (TOTP secret, OTP code, and trusted devices)
     * after verifying the acting System Administrator's password.
     */
    public function reset(Request $request, $id): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $request->validate([
            'current_admin_password' => ['required', 'current_password'],
        ]);

        $target = User::findOrFail($id);
        abort_if($target->isSuperAdmin() && ! $request->user()?->isSuperAdmin(), 404);

        $target->forceFill([
            'two_factor_code' => null,
            'two_factor_expires_at' => null,
            'totp_secret' => null,
            'totp_consumed_counter' => null,
        ])->save();

        AccountStatus::revokeTrustedDevices([$target->id]);

        AuditTrail::record('admin_two_factor_reset', 'users', (string) $target->id, afterState: [
            'target_user_id' => $target->id,
            'target_email' => $target->email,
            'reset_by' => $request->user()->id,
        ]);

        return back()->with('success', "Two-factor authentication reset for {$target->name} ({$target->email}).");
    }
}
