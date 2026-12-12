<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PasswordRecoveryCodeNotification;
use App\Notifications\RegistrationCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmailAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_requires_a_single_use_email_code(): void
    {
        Notification::fake();
        $email = 'registration@example.test';
        $this->postJson('/api/auth/register/email-code', ['email' => $email])->assertOk();
        $code = Notification::sent(new \Illuminate\Notifications\AnonymousNotifiable, RegistrationCodeNotification::class)->first()->code;
        $this->assertNotEquals($code, DB::table('email_verification_codes')->where('email', $email)->value('code_hash'));
        $draft = ['email' => $email, 'name' => 'Test Customer', 'password' => 'StrongPass123!', 'password_confirmation' => 'StrongPass123!'];
        $this->postJson('/api/auth/register', $draft)->assertUnprocessable()->assertJsonValidationErrors('email_code');
        $this->postJson('/api/auth/register', $draft + ['email_code' => '000000'])->assertUnprocessable();
        $this->assertDatabaseHas('email_verification_codes', ['email' => $email, 'attempts' => 1]);
        $this->postJson('/api/auth/register', $draft + ['email_code' => $code])->assertCreated()->assertJsonStructure(['data' => ['token']]);
        $this->assertNotNull(User::where('email', $email)->firstOrFail()->email_verified_at);
        $this->assertDatabaseMissing('email_verification_codes', ['email' => $email]);
    }

    public function test_registration_expiry_and_attempt_limit(): void
    {
        Notification::fake();
        $email = 'expiry@example.test';
        app(\App\Services\RegistrationVerificationService::class)->send($email);
        $code = Notification::sent(new \Illuminate\Notifications\AnonymousNotifiable, RegistrationCodeNotification::class)->first()->code;
        $draft = ['email' => $email, 'name' => 'Test Customer', 'password' => 'StrongPass123!', 'password_confirmation' => 'StrongPass123!'];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/auth/register', $draft + ['email_code' => '000000'])->assertUnprocessable();
            Cache::flush();
        }
        $this->postJson('/api/auth/register', $draft + ['email_code' => $code])->assertUnprocessable();
        $this->travel(11)->minutes();
        Cache::flush();
        $this->postJson('/api/auth/register', $draft + ['email_code' => $code])->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_recovery_code_changes_password_once_and_revokes_sessions(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'recovery@example.test', 'password' => 'OldPass123!']);
        $user->createToken('test');
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        $code = Notification::sent($user, PasswordRecoveryCodeNotification::class)->first()->code;
        $this->assertTrue(Hash::check('OldPass123!', $user->fresh()->password));
        $draft = ['email' => $user->email, 'token' => $code, 'password' => 'NewPass123!', 'password_confirmation' => 'NewPass123!'];
        $this->postJson('/api/auth/reset-password', $draft)->assertOk();
        $this->assertTrue(Hash::check('NewPass123!', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/auth/reset-password', $draft)->assertUnprocessable();
    }

    public function test_recovery_code_expires_and_wrong_guesses_are_limited(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'limited@example.test', 'password' => 'OldPass123!']);
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        $code = Notification::sent($user, PasswordRecoveryCodeNotification::class)->first()->code;
        $draft = ['email' => $user->email, 'password' => 'NewPass123!', 'password_confirmation' => 'NewPass123!'];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/auth/reset-password', $draft + ['token' => '000000'])->assertUnprocessable();
        }
        $this->postJson('/api/auth/reset-password', $draft + ['token' => $code])->assertUnprocessable();
        $this->travel(61)->minutes();
        $this->postJson('/api/auth/reset-password', $draft + ['token' => $code])->assertUnprocessable();
        $this->assertTrue(Hash::check('OldPass123!', $user->fresh()->password));
    }

    public function test_mail_failure_returns_a_readable_error_and_rolls_back_the_code(): void
    {
        Notification::shouldReceive('send')->once()->andThrow(
            new \Symfony\Component\Mailer\Exception\TransportException('Connection refused at 127.0.0.1:2525')
        );
        $this->postJson('/api/auth/register/email-code', ['email' => 'mail-failure@example.test'])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Hiện chưa gửi được email xác thực. Vui lòng thử lại sau hoặc liên hệ nhà hàng.')
            ->assertJsonMissingPath('exception');
        $this->assertDatabaseMissing('email_verification_codes', ['email' => 'mail-failure@example.test']);
    }
}
