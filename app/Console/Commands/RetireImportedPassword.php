<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AccountSecurity;
use App\Services\AuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class RetireImportedPassword extends Command
{
    protected $signature = 'accounts:retire-import {user : Reviewed numeric account ID} {--apply}';

    protected $description = 'Invalidate a legacy CSV credential after confirming account ownership and recovery access';

    public function handle(AccountSecurity $security): int
    {
        $id = $this->argument('user');
        if (! ctype_digit($id) || ! User::whereKey($id)->exists()) {
            $this->error('Unknown account ID.');

            return self::FAILURE;
        }
        if (! $this->option('apply')) {
            $this->line('Dry run. Confirm the account and recovery mailbox before using --apply.');

            return self::SUCCESS;
        }
        DB::transaction(function () use ($id, $security) {
            $user = User::lockForUpdate()->findOrFail($id);
            $user->password = Str::random(64);
            $user->save();
            Password::deleteToken($user);
            $security->revoke($user);
            AuditService::log('account.import_credential_retired', 'User', $user->id);
        });
        $this->info('Password, sessions and tokens invalidated. The account owner can now use Forgot password.');

        return self::SUCCESS;
    }
}
