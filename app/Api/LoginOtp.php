<?php

namespace App\Api;

use App\Models\User;
use App\Services\Integrations\NotificationDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Sign-in identifiers and one-time codes (Phase 2, client sheet rows 139 / 140).
 *
 *   resolve()  an employee signs in with their email, employee ID (employees.employee_id) or registered
 *              mobile number (employees.phone); a number shared by several accounts is refused so the
 *              wrong person is never signed in.
 *   send()     passwordless sign-in: a 6-digit code goes by SMS through the company's SMS integration
 *              (Settings → Integrations: Twilio, MSG91, Textlocal or a custom gateway). Only a hash is
 *              stored; the code expires after EXPIRES_MINUTES, allows MAX_ATTEMPTS tries, works once,
 *              and a new code replaces the previous one. Requests are rate limited per number and IP.
 *   verify()   checks the code and returns the user; AuthController then applies the same account
 *              checks as a password sign-in and issues the token.
 */
class LoginOtp
{
    public const EXPIRES_MINUTES = 5;
    public const MAX_ATTEMPTS = 5;
    public const RESEND_SECONDS = 60;
    public const CODE_LENGTH = 6;

    public static function ready(): bool
    {
        return Schema::hasTable('login_otps');
    }

    /** Does this look like a mobile number (10–13 digits, optional +, spaces, dashes, brackets)? */
    public static function looksLikePhone(string $value): bool
    {
        $digits = preg_replace('/\D/', '', $value);

        return (bool) preg_match('/^\+?[\d\s\-().]{10,20}$/', trim($value)) && strlen($digits) >= 10 && strlen($digits) <= 13;
    }

    /** The comparable part of a number: its last 10 digits (an Indian mobile without +91 / 0). */
    public static function phoneKey(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value);

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    /**
     * Find the account behind a sign-in identifier.
     *
     * @return array{user: ?User, method: string, ambiguous: bool}
     */
    public static function resolve(string $identifier): array
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return ['user' => null, 'method' => 'email', 'ambiguous' => false];
        }
        if (str_contains($identifier, '@')) {
            return ['user' => User::whereRaw('lower(email) = lower(?)', [$identifier])->first(), 'method' => 'email', 'ambiguous' => false];
        }
        if (self::looksLikePhone($identifier)) {
            $ids = self::usersWithPhone($identifier);
            if (count($ids) > 1) {
                return ['user' => null, 'method' => 'mobile', 'ambiguous' => true];
            }
            if ($ids) {
                return ['user' => User::find($ids[0]), 'method' => 'mobile', 'ambiguous' => false];
            }
            // not a known mobile: it may still be an all-digit employee ID — fall through
        }
        $uid = DB::table('employees')->whereRaw('lower(employee_id) = lower(?)', [$identifier])->value('user_id');

        return ['user' => $uid ? User::find($uid) : null, 'method' => 'employee_id', 'ambiguous' => false];
    }

    /** @return int[] user ids whose employee profile has this registered mobile number (employees.phone) */
    public static function usersWithPhone(string $phone): array
    {
        $key = self::phoneKey($phone);
        if (strlen($key) < 10) {
            return [];
        }
        $match = fn ($col) => "right(regexp_replace(coalesce(e.{$col}, ''), '[^0-9]', '', 'g'), 10) = ?";

        return DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')
            ->whereRaw($match('phone'), [$key])
            ->distinct()->pluck('e.user_id')->map(fn ($v) => (int) $v)->values()->all();
    }

    /**
     * Send a sign-in code to a registered mobile number. Unknown numbers get the same answer as known
     * ones (no account enumeration); a known number whose company can't send SMS gets a clear error.
     *
     * @return array{message: string, resendIn: int, expiresIn: int}
     */
    public static function send(string $mobile, ?string $ip): array
    {
        if (! self::looksLikePhone($mobile)) {
            throw ValidationException::withMessages(['mobile' => 'Enter your registered mobile number (10 digits, with or without +91).']);
        }
        $key = self::phoneKey($mobile);
        $generic = ['message' => 'If this number is registered, a sign-in code has been sent by SMS.', 'resendIn' => self::RESEND_SECONDS, 'expiresIn' => self::EXPIRES_MINUTES * 60];

        // 5 codes per number per 15 min protects each account; per IP is generous (a whole office often shares one IP)
        foreach (["otp-send:{$key}" => 5, 'otp-send-ip:' . $ip => 100] as $limiter => $max) {
            if (RateLimiter::tooManyAttempts($limiter, $max)) {
                throw ValidationException::withMessages(['mobile' => 'Too many code requests. Try again in ' . ceil(RateLimiter::availableIn($limiter) / 60) . ' minute(s).']);
            }
            RateLimiter::hit($limiter, 900);
        }

        $ids = self::usersWithPhone($mobile);
        if (count($ids) > 1) {
            throw ValidationException::withMessages(['mobile' => 'This mobile number is registered to more than one account. Sign in with your email or employee ID instead.']);
        }
        $user = $ids ? User::find($ids[0]) : null;
        if (! $user) {
            return $generic;
        }
        $last = DB::table('login_otps')->where('user_id', $user->id)->whereNull('used_at')->orderByDesc('id')->first();
        if ($last && now()->diffInSeconds($last->created_at, true) < self::RESEND_SECONDS) {
            $wait = self::RESEND_SECONDS - (int) now()->diffInSeconds($last->created_at, true);
            throw ValidationException::withMessages(['mobile' => "A code was just sent. You can ask for a new one in {$wait} seconds."]);
        }

        $code = str_pad((string) random_int(0, 10 ** self::CODE_LENGTH - 1), self::CODE_LENGTH, '0', STR_PAD_LEFT);
        $companyId = ActiveRole::companyId($user);
        $phone = (string) DB::table('employees')->where('user_id', $user->id)->value('phone');
        $result = app(NotificationDispatcher::class)->notify('auth.login_otp', $companyId, [
            'user_id' => $user->id, 'name' => $user->name, 'phone' => $phone,
        ], [
            'otp' => $code, 'minutes' => self::EXPIRES_MINUTES,
            'message' => "{$code} is your sign-in code. It expires in " . self::EXPIRES_MINUTES . ' minutes. Do not share it with anyone.',
        ], ['sms']);
        $sent = collect($result)->contains(fn ($r) => in_array($r['status'] ?? '', ['sent', 'queued'], true));
        if (! $sent) {
            AuditLog::record('login_otp_failed', 'auth', $user->id, 'Sign-in code could not be sent: ' . ($result[0]['message'] ?? 'no SMS provider'), [], $user, $companyId);
            throw ValidationException::withMessages(['mobile' => "We couldn't send a code to this number: SMS sign-in isn't set up for your company yet. Sign in with your email or employee ID and password, or ask HR to connect an SMS provider (Settings → Integrations)."]);
        }

        // a new code replaces any earlier unused one
        DB::table('login_otps')->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
        DB::table('login_otps')->insert([
            'user_id' => $user->id, 'phone' => $key, 'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::EXPIRES_MINUTES), 'attempts' => 0, 'ip' => $ip,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        AuditLog::record('login_otp_sent', 'auth', $user->id, 'Sign-in code sent by SMS to ' . self::mask($phone), [], $user, $companyId);

        return $generic;
    }

    /** Check a code; returns the user on success. */
    public static function verify(string $mobile, string $code): User
    {
        $code = preg_replace('/\D/', '', $code);
        $wrong = fn (string $msg = 'The code is incorrect or has expired. Ask for a new code.') => ValidationException::withMessages(['otp' => $msg]);
        if (! self::looksLikePhone($mobile) || strlen($code) !== self::CODE_LENGTH) {
            throw $wrong('Enter the ' . self::CODE_LENGTH . '-digit code from the SMS.');
        }
        $ids = self::usersWithPhone($mobile);
        if (count($ids) !== 1) {
            throw $wrong();
        }
        $otp = DB::table('login_otps')->where('user_id', $ids[0])->whereNull('used_at')->orderByDesc('id')->first();
        if (! $otp || now()->greaterThan($otp->expires_at) || (int) $otp->attempts >= self::MAX_ATTEMPTS) {
            throw $wrong();
        }
        if (! Hash::check($code, $otp->code_hash)) {
            $attempts = (int) $otp->attempts + 1;
            DB::table('login_otps')->where('id', $otp->id)->update(['attempts' => $attempts, 'updated_at' => now()]
                + ($attempts >= self::MAX_ATTEMPTS ? ['used_at' => now()] : []));
            $left = self::MAX_ATTEMPTS - $attempts;
            throw $wrong($left > 0 ? "The code is incorrect. {$left} attempt(s) left." : 'Too many wrong codes. Ask for a new code.');
        }
        DB::table('login_otps')->where('id', $otp->id)->update(['used_at' => now(), 'updated_at' => now()]);

        return User::findOrFail($ids[0]);
    }

    /** +91 98•••••210 */
    public static function mask(string $phone): string
    {
        $d = preg_replace('/\D/', '', $phone);

        return strlen($d) >= 6 ? substr($d, 0, 2) . str_repeat('•', max(0, strlen($d) - 5)) . substr($d, -3) : '•••';
    }
}
