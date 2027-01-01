<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_unverified_accounts_must_verify_before_entering_the_portal(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->get('/dashboard')->assertRedirect('/verify-email');
        $this->getJson('/api/user')->assertForbidden();
    }

    public function test_active_sessions_can_be_revoked_and_old_tokens_are_deleted(): void
    {
        $user = User::factory()->create();
        $user->createToken('example', ['read']);
        $this->actingAs($user)->post('/profile/revoke', ['current_password' => 'password'])->assertRedirect('/login');
        $this->assertGuest();
        $this->assertCount(0, $user->tokens()->get());
        $this->actingAs($user->fresh())->withSession(['account_version' => 0])->get('/dashboard')->assertRedirect('/login');
    }

    public function test_staff_mfa_requires_confirmation_and_rejects_replay(): void
    {
        $staff = User::factory()->instructor()->create();
        $this->actingAs($staff)->post('/profile/mfa/start', ['current_password' => 'password'])->assertRedirect();
        $secret = session('mfa_enrollment.secret');
        $this->assertNotEmpty($secret);
        $otp = new Google2FA;
        $code = $otp->getCurrentOtp($secret);
        $this->post('/profile/mfa/confirm', ['code' => $code])->assertSessionHasNoErrors();
        $recovery = session('mfa_backup');
        $this->assertNotNull($staff->fresh()->mfa_secret);
        $this->assertStringNotContainsString($secret, $staff->fresh()->toJson());
        $this->post('/logout');
        $credentials = ['email' => $staff->email, 'password' => 'password'];
        $this->post('/login', $credentials)->assertSessionHasErrors('code');
        $this->post('/login', $credentials + ['code' => $code])->assertSessionHasErrors('code');
        $next = $otp->oathTotp($secret, $otp->getTimestamp() + 1);
        $this->post('/login', $credentials + ['code' => $next])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($staff);
        $this->post('/logout');
        $this->post('/login', $credentials + ['code' => $next])->assertSessionHasErrors('code');
        $this->post('/login', $credentials + ['code' => $recovery])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($staff);
        $this->assertNull($staff->fresh()->mfa_recovery);
        $this->assertNull($staff->fresh()->mfa_secret);
    }

    public function test_legacy_remediation_is_explicit_and_scoped(): void
    {
        $student = User::factory()->create();
        $peer = User::factory()->create();
        $this->artisan('accounts:retire-import', ['user' => (string) $student->id])->assertSuccessful();
        $this->assertSame($student->password, $student->fresh()->password);
        $this->artisan('accounts:retire-import', ['user' => (string) $student->id, '--apply' => true])->assertSuccessful();
        $this->assertNotSame($student->password, $student->fresh()->password);
        $this->assertSame($peer->password, $peer->fresh()->password);
    }
}
