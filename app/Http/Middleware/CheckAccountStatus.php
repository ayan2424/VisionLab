<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * CheckAccountStatus — Rejects requests from suspended users.
 *
 * Applied globally to all authenticated routes. If a user's status
 * becomes 'suspended' during an active session, their session is
 * invalidated and they are redirected to login with a clear message.
 */
class CheckAccountStatus
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $revoked = $user && $request->hasSession() && ! ($user->currentAccessToken() instanceof \Laravel\Sanctum\PersonalAccessToken)
            && (int) $request->session()->get('account_version', 0) !== (int) $user->session_version;

        if ($user && ($user->isSuspended() || $revoked)) {
            if (!$request->hasSession()) {
                return response()->json(['message' => 'Account suspended.'], 403);
            }
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with(
                'status',
                $revoked ? 'Your session was revoked. Please sign in again.' : 'Your account has been suspended. Please contact an administrator.'
            );
        }

        return $next($request);
    }
}
