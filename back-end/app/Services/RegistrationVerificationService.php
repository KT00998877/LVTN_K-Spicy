<?php

namespace App\Services;

use App\Notifications\RegistrationCodeNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class RegistrationVerificationService
{
    public function send(string $email): void
    {
        Cache::lock('registration-code:'.hash('sha256', $email), 30)->block(5, function () use ($email) {
            $existing = DB::table('email_verification_codes')->where('email', $email)->first();
            if ($existing && now()->subMinute()->lt($existing->sent_at)) {
                throw ValidationException::withMessages(['email' => 'Vui lòng chờ 60 giây trước khi gửi lại mã.']);
            }
            $code = (string) random_int(100000, 999999);
            DB::transaction(function () use ($email, $code) {
                DB::table('email_verification_codes')->updateOrInsert(['email' => $email], [
                    'code_hash' => Hash::make($code), 'attempts' => 0,
                    'expires_at' => now()->addMinutes(10), 'sent_at' => now(),
                ]);
                Notification::route('mail', $email)->notify(new RegistrationCodeNotification($code));
            });
        });
    }

    public function register(array $data, \Illuminate\Http\Request $request): array
    {
        $result = DB::transaction(function () use ($data, $request) {
            $query = DB::table('email_verification_codes')->where('email', $data['email']);
            $entry = (clone $query)->lockForUpdate()->first();
            if (!$entry || now()->gte($entry->expires_at) || $entry->attempts >= 5) return null;
            if (!Hash::check($data['email_code'], $entry->code_hash)) {
                $query->increment('attempts');
                return null;
            }
            $result = app(AuthService::class)->register($data, $request);
            $result['user']->forceFill(['email_verified_at' => now()])->save();
            $query->delete();
            return $result;
        });
        if (!$result) {
            throw ValidationException::withMessages(['email_code' => 'Mã không đúng, hết hạn hoặc đã nhập sai 5 lần. Vui lòng gửi lại mã.']);
        }
        return $result;
    }
}
