<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountSecurity;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

class AccountSecurityController extends Controller
{
    public function revoke(Request $request, AccountSecurity $security): RedirectResponse
    {
        abort_if($request->session()->has('impersonator_id'), 403);
        $request->validate(['current_password' => 'required|current_password']);
        $security->revoke($request->user());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login')->with('status', 'Signed out on all devices. API tokens revoked.');
    }

    public function mfa(Request $request, string $action, Google2FA $otp, AccountSecurity $security): RedirectResponse
    {
        $user = $request->user();
        abort_unless(($user->isAdmin() || $user->isInstructor()) && ! $request->session()->has('impersonator_id'), 403);
        if ($action === 'start') {
            $request->validate(['current_password' => 'required|current_password']);
            abort_if($user->mfa_secret, 409);
            session(['mfa_enrollment' => ['id' => $user->id, 'secret' => $otp->generateSecretKey(), 'expires' => now()->addMinutes(10)->timestamp]]);

            return redirect('/profile');
        }

        $request->validate(['code' => 'required|string|max:32']);
        DB::transaction(function () use ($user, $action, $request, $otp, $security) {
            $account = User::lockForUpdate()->findOrFail($user->id);
            if ($action === 'confirm') {
                $pending = session('mfa_enrollment');
                if ($account->mfa_secret || ! $pending || $pending['id'] !== $account->id || $pending['expires'] <= now()->timestamp) {
                    throw ValidationException::withMessages(['code' => 'Setup expired. Start again.']);
                }
                $step = $otp->verifyKeyNewer($pending['secret'], $request->code, 0, 1);
                if ($step === false) {
                    throw ValidationException::withMessages(['code' => 'Enter the current six-digit code.']);
                }
                $account->mfa_secret = $pending['secret'];
                $account->mfa_last_step = $step;
                $recovery = Str::random(32);
                $account->mfa_recovery = Hash::make($recovery);
                $request->session()->forget('mfa_enrollment');
                $request->session()->flash('mfa_backup', $recovery);
            } else {
                $request->validate(['current_password' => 'required|current_password']);
                if (! $account->mfa_secret || ! $security->verify($account, $request->code)) {
                    throw ValidationException::withMessages(['code' => 'Enter a fresh authenticator or recovery code.']);
                }
                $account->mfa_secret = null;
                $account->mfa_last_step = null;
                $account->mfa_recovery = null;
            }
            $account->save();
            $security->revoke($account);
            $request->session()->put('account_version', $account->session_version);
            AuditService::log('account.mfa_'.$action, 'User', $account->id);
        });

        return redirect('/profile')->with('success','Authenticator settings updated. Other sessions revoked.');
    }
}
