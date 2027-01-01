<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

final class AccountSecurity
{
    public function verify(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code) {
            $account = User::lockForUpdate()->findOrFail($user->id);
            if ($account->password !== $user->password || ! $account->isActive()) {
                return false;
            }
            if (! $account->mfa_secret) {
                return true;
            }
            if (strlen($code) === 32 && $account->mfa_recovery && Hash::check($code, $account->mfa_recovery)) {
                $account->mfa_recovery = null;
                $account->mfa_secret = null;
                $account->mfa_last_step = null;
                $account->save();
                $this->revoke($account);
                $user->refresh();
                session()->flash('status', 'Recovery code used. Set up a new authenticator in Account Settings.');
                AuditService::log('account.recovery_used', 'User', $account->id);

                return true;
            }
            if (! preg_match('/^\d{6}$/D', $code)) {
                return false;
            }
            $step = (new Google2FA)->verifyKeyNewer($account->mfa_secret, $code, $account->mfa_last_step, 1);
            if ($step === false) {
                return false;
            }
            $account->mfa_last_step = $step;
            $account->save();

            return true;
        });
    }

    public function revoke(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->increment('session_version', 1, ['remember_token' => Str::random(60)]);
            $user->tokens()->delete();
            AuditService::log('account.sessions_revoked', 'User', $user->id);
        });
    }
}
