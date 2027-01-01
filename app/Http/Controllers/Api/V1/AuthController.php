<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ActiveRole;
use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\PasswordPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuthController extends Controller
{
    /** POST /api/v1/auth/login  { email, password, device? } → { token, ...me } */
    public function login(Request $request): JsonResponse
    {
        // Phase 2 (rows 139/140): sign in with email, employee ID or registered mobile number.
        // `login` is the identifier; `email` is still accepted from older clients.
        $data = $request->validate([
            'login' => 'nullable|string|max:255',
            'email' => 'nullable|string|max:255',
            'password' => 'required|string',
            'device' => 'nullable|string|max:100',
        ]);
        $identifier = trim((string) ($data['login'] ?? $data['email'] ?? ''));
        if ($identifier === '') {
            throw ValidationException::withMessages(['email' => 'Enter your email, employee ID or mobile number.']);
        }
        $found = \App\Api\LoginOtp::resolve($identifier);
        if ($found['ambiguous']) {
            throw ValidationException::withMessages(['email' => 'This mobile number is registered to more than one account. Sign in with your email or employee ID instead.']);
        }
        $user = $found['user'];
        // one limit per account, whichever identifier is used (no bypass by switching email ↔ employee ID)
        $throttle = 'login:' . ($user ? 'u' . $user->id : strtolower($identifier)) . '|' . $request->ip();
        // failed-attempt limit comes from the account's company (Security settings, default 5)
        $companyId = $user ? ActiveRole::companyId($user) : null;
        $maxAttempts = PasswordPolicy::get($companyId)['loginMaxAttempts'];
        if (RateLimiter::tooManyAttempts($throttle, $maxAttempts)) {
            if ($user) {
                AuditLog::record('login_locked', 'auth', $user->id, "Sign-in blocked after {$maxAttempts} failed attempts", [], $user, $companyId);
            }
            throw ValidationException::withMessages([
                'email' => 'Too many login attempts. Try again in ' . RateLimiter::availableIn($throttle) . ' seconds.',
            ]);
        }

        if (! $user || ! $user->password || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($throttle, 60);
            if ($user) {
                AuditLog::record('login_failed', 'auth', $user->id, 'Failed sign-in (wrong password)', [], $user, $companyId);
            }
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }
        RateLimiter::clear($throttle);

        return $this->completeLogin($user, $data['device'] ?? null, $companyId, $found['method']);
    }

    /**
     * Account checks every successful sign-in passes (password or one-time code), then the token.
     * Phase 2: shared by login() and otpVerify() so both apply exactly the same rules.
     */
    private function completeLogin(User $user, ?string $device, ?int $companyId, string $method): JsonResponse
    {
        // Employment status (on_leave, probation) is not an account status: only a blocked
        // account is refused here.
        if (in_array(strtolower((string) ($user->status ?? 'active')), ['inactive', 'suspended', 'disabled'], true)) {
            AuditLog::record('login_failed', 'auth', $user->id, 'Sign-in refused: account not active', [], $user, $companyId);
            throw ValidationException::withMessages(['email' => 'This account is not active. Contact your administrator.']);
        }
        // tenant lifecycle: a suspended / archived / closing company account limits who can sign in
        if ($companyId && \App\Api\Tenants::ready()
            && ($blocked = \App\Api\Tenants::block(\Illuminate\Support\Facades\DB::table('users')->find($companyId), $user))) {
            AuditLog::record('login_failed', 'auth', $user->id, 'Sign-in refused: ' . $blocked[1], [], $user, $companyId);
            throw ValidationException::withMessages(['email' => $blocked[1]]);
        }
        if ($user->type !== 'superadmin' && $user->type !== 'company' && (int) ($user->is_enable_login ?? 1) === 0) {
            AuditLog::record('login_failed', 'auth', $user->id, 'Sign-in refused: login disabled', [], $user, $companyId);
            throw ValidationException::withMessages(['email' => 'Login is disabled for this account.']);
        }

        $newToken = $user->createToken($device ?: 'spa');
        // keep the role the person last used (per-user preference), without moving other sessions
        ActiveRole::primeSession($user, $newToken->accessToken);
        $token = $newToken->plainTextToken;

        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'last_login_at')) {
            $user->forceFill(['last_login_at' => now()])->saveQuietly();
        }
        $how = ['email' => 'email', 'employee_id' => 'employee ID', 'mobile' => 'mobile number', 'otp' => 'one-time code (SMS)'][$method] ?? $method;
        AuditLog::record('login', 'auth', $user->id, "Signed in with {$how}" . (! empty($device) ? " ({$device})" : ''), [], $user, $companyId);

        return response()->json(['token' => $token] + self::payloadFor($user));
    }

    /** POST /api/v1/auth/otp/send { mobile } — text a one-time sign-in code to a registered mobile (Phase 2, row 140). */
    public function otpSend(Request $request): JsonResponse
    {
        $data = $request->validate(['mobile' => 'required|string|max:32']);
        if (! \App\Api\LoginOtp::ready()) {
            throw new HttpException(503, 'Sign-in by one-time code is not installed yet. Run the database migrations.');
        }

        return response()->json(\App\Api\LoginOtp::send($data['mobile'], $request->ip()));
    }

    /** POST /api/v1/auth/otp/verify { mobile, otp, device? } → { token, ...me } — passwordless sign-in (Phase 2, row 140). */
    public function otpVerify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => 'required|string|max:32',
            'otp' => 'required|string|max:12',
            'device' => 'nullable|string|max:100',
        ]);
        if (! \App\Api\LoginOtp::ready()) {
            throw new HttpException(503, 'Sign-in by one-time code is not installed yet. Run the database migrations.');
        }
        $limiter = 'otp-verify:' . \App\Api\LoginOtp::phoneKey($data['mobile']) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($limiter, 10)) {
            throw ValidationException::withMessages(['otp' => 'Too many attempts. Try again in ' . RateLimiter::availableIn($limiter) . ' seconds.']);
        }
        RateLimiter::hit($limiter, 600);
        $user = \App\Api\LoginOtp::verify($data['mobile'], $data['otp']);
        RateLimiter::clear($limiter);

        return $this->completeLogin($user, $data['device'] ?? null, ActiveRole::companyId($user), 'otp');
    }

    /**
     * POST /api/v1/auth/register — public company self-registration (QA M1-B1).
     * Accepts `company` (mobile/legacy) or `name` (SPA sign-up) for the company name, an optional
     * `referral_code`, and `plan` when a specific plan is requested. Honours the platform's
     * `enableRegistration` / `emailVerification` settings: when verification is on, the account is
     * created but no token is issued (the response is `{verify: true}`).
     */
    public function register(Request $request): JsonResponse
    {
        if (! isSaas()) {
            // self-service sign-up only exists in SaaS mode (IS_SAAS=true in .env, then config:clear)
            return response()->json([
                'message' => 'Company sign-up is not available on this server. Contact the administrator.',
                'code' => 'registration_unavailable',
            ], 404);
        }
        $enabled = DB::table('settings')->where('user_id', 1)->where('key', 'enableRegistration')->value('value');
        if (in_array($enabled, ['0', 'off', 'false'], true)) {
            throw ValidationException::withMessages(['email' => 'Registration is currently closed.']);
        }
        $data = $request->validate([
            'company' => 'nullable|string|max:255',
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'password' => 'required|string|min:8|confirmed',
            'plan' => 'nullable|string|max:100',
            'referral_code' => 'nullable|string|max:50',
        ]);

        $throttle = 'register:' . $request->ip();
        if (RateLimiter::tooManyAttempts($throttle, 5)) {
            throw ValidationException::withMessages(['email' => 'Too many sign-up attempts. Try again later.']);
        }
        RateLimiter::hit($throttle, 300);

        if (User::whereRaw('lower(email) = lower(?)', [$data['email']])->exists()) {
            throw ValidationException::withMessages(['email' => 'This email already has an account.']);
        }

        $companyName = trim((string) ($data['company'] ?? $data['name']));
        // ?plan= from the landing page may be the plan id or its name
        $chosen = ! empty($data['plan'])
            ? DB::table('plans')->where('is_plan_enable', 'on')->where(fn ($q) => ctype_digit((string) $data['plan'])
                ? $q->where('id', (int) $data['plan'])
                : $q->whereRaw('lower(name) = lower(?)', [$data['plan']]))->first()
            : null;
        $default = DB::table('plans')->where('is_default', true)->orderBy('price')->first();
        $plan = $chosen ?? $default;
        $trial = $plan && (float) $plan->price > 0 && in_array($plan->is_trial, ['on', '1', 1, true], true) && (int) $plan->trial_day > 0;
        // a paid plan without a trial is never given away at sign-up: start on the default plan, go to checkout
        $checkoutPlan = null;
        if ($plan && (float) $plan->price > 0 && ! $trial) {
            $checkoutPlan = (int) $plan->id;
            $plan = $default && (float) $default->price <= 0 ? $default : null;
        }

        $user = new User();
        $user->name = $companyName;
        $user->email = strtolower(trim($data['email']));
        $user->password = Hash::make($data['password']);
        $user->type = 'company';
        $user->status = 'active';
        $user->lang = 'en';
        $user->created_by = DB::table('users')->where('type', 'superadmin')->value('id') ?? 0;
        if (! empty($data['referral_code'])
            && User::where('referral_code', $data['referral_code'])->where('type', 'company')->exists()) {
            $user->used_referral_code = $data['referral_code'];
        }
        $verify = DB::table('settings')->where('user_id', 1)->where('key', 'emailVerification')->value('value');
        $user->email_verified_at = in_array($verify, ['1', 'on', 'true'], true) ? null : now();
        if ($plan) {
            $user->plan_id = $plan->id;
            $user->plan_is_active = 1;
            $user->plan_expire_date = null;   // free plans do not expire (QA M1-B5); trials end at trial_expire_date
            if ($trial) {
                $user->is_trial = 'on';
                $user->trial_day = (int) $plan->trial_day;
                $user->trial_expire_date = now()->addDays((int) $plan->trial_day)->toDateString();
            }
        }
        if ($checkoutPlan) {
            $user->requested_plan = $checkoutPlan;
        }
        $user->save();

        defaultRoleAndSetting($user);
        try { // tenant provisioning: Indian starter masters the new company can edit or delete
            \App\Api\TenantAdmin::provision((int) $user->id, $user);
        } catch (\Throwable $e) {
            report($e);
        }

        if ($user->email_verified_at === null) {
            try {
                event(new \Illuminate\Auth\Events\Registered($user));
            } catch (\Throwable $mailError) {
                report($mailError);
            }

            return response()->json(['verify' => true, 'message' => 'Account created. Check your email to verify it, then sign in.'], 201);
        }

        $token = $user->createToken('spa')->plainTextToken;
        DB::table('users')->where('id', $user->id)->update(['last_login_at' => now()]);

        return response()->json(['token' => $token, 'checkoutPlan' => $checkoutPlan] + self::payloadFor($user->fresh()), 201);
    }

    /** GET /api/v1/auth/me */
    public function me(Request $request): JsonResponse
    {
        return response()->json(self::payloadFor($request->user()));
    }

    /**
     * PUT /api/v1/auth/active-role { role }
     *
     * Switch the mode this account works in. The role must already be assigned to the user, come
     * from the user's own company, and the account must be active. Employee mode additionally
     * requires a linked employee profile. The choice is saved per user (re-login) and per token
     * (other devices keep their own session), then the refreshed payload is returned.
     */
    public function setActiveRole(Request $request): JsonResponse
    {
        $data = $request->validate(['role' => 'required|string|max:100']);
        $user = $request->user();
        $from = ActiveRole::effective($user);

        ActiveRole::apply($user, (string) $data['role']);
        AuditLog::record('role_switch', 'auth', $user->id, "Switched role from {$from} to " . ActiveRole::effective($user), ['activeRole' => [$from, ActiveRole::effective($user)]], $user);

        return response()->json(self::payloadFor($user));
    }

    /** POST /api/v1/auth/logout */
    public function logout(Request $request): JsonResponse
    {
        AuditLog::record('logout', 'auth', $request->user()->id, 'Signed out', [], $request->user());
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['ok' => true]);
    }

    /** PATCH /api/v1/auth/password { current_password, password, password_confirmation } */
    public function password(Request $request): JsonResponse
    {
        \App\Api\SupportAccess::deny(new \App\Api\ApiContext($request->user()), 'change passwords');
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            AuditLog::record('password_change_failed', 'auth', $user->id, 'Password change refused: wrong current password', [], $user);
            throw ValidationException::withMessages(['current_password' => 'Current password is incorrect.']);
        }
        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'The new password must be different from the current one.']);
        }
        $companyId = ActiveRole::companyId($user);
        PasswordPolicy::assert($data['password'], $companyId);
        $user->password = Hash::make($data['password']);
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'password_changed_at')) {
            $user->password_changed_at = now();
        }
        $user->save();
        // other devices must sign in again with the new password (company setting, default on)
        if (PasswordPolicy::get($companyId)['logoutOnPasswordChange']) {
            $current = $user->currentAccessToken();
            $user->tokens()->when($current && method_exists($current, 'getKey'), fn ($q) => $q->where('id', '!=', $current->getKey()))->delete();
        }
        AuditLog::record('password_changed', 'auth', $user->id, 'Changed own password', [], $user, $companyId);

        return response()->json(['ok' => true]);
    }

    /** POST /api/v1/auth/forgot-password { email } */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email']);
        $user = User::whereRaw('lower(email) = lower(?)', [$data['email']])->first();
        $debug = null;
        $mailError = null;

        if ($user) {
            // The broker stores a hash; the plaintext token only exists here, so build the link
            // ourselves instead of reading it back from password_reset_tokens.
            $token = Password::broker()->createToken($user);
            $url = rtrim((string) (env('FRONTEND_URL') ?: config('app.url')), '/')
                . '/reset-password?token=' . $token . '&email=' . urlencode($user->email);
            try {
                Mail::raw("Reset your password by opening this link:\n\n{$url}\n\nThe link expires in 60 minutes.", function ($message) use ($user) {
                    $message->to($user->email)->subject('Reset your password');
                });
            } catch (\Throwable $e) {
                $mailError = $e->getMessage();
            }
            if (config('app.debug')) {
                $debug = $url;
            }
        }

        return response()->json(array_filter([
            'message' => 'If that email is registered, a password reset link has been sent.',
            'debug_reset_url' => $debug,
            'mail_error' => $mailError,
        ], fn ($v) => $v !== null));
    }

    /** POST /api/v1/auth/reset-password { token, email, password, password_confirmation } */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $target = User::whereRaw('lower(email) = lower(?)', [$data['email']])->first();
        if ($target) {
            PasswordPolicy::assert($data['password'], ActiveRole::companyId($target));
        }
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => Hash::make($password)]
                + (\Illuminate\Support\Facades\Schema::hasColumn('users', 'password_changed_at') ? ['password_changed_at' => now()] : []))->save();
            $user->tokens()->delete();
            AuditLog::record('password_reset', 'auth', $user->id, 'Password reset with an emailed link', [], $user);
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => __($status)]);
        }

        return response()->json(['message' => 'Password reset. Sign in with your new password.']);
    }

    /** POST /api/v1/auth/email/verification-notification */
    public function sendVerification(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Email is already verified.']);
        }

        $url = URL::temporarySignedRoute('api.verify-email', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]);

        $error = null;
        try {
            Mail::raw("Confirm your email address by opening this link:\n\n{$url}\n\nThe link expires in 60 minutes.", function ($message) use ($user) {
                $message->to($user->email)->subject('Verify your email address');
            });
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        return response()->json(array_filter([
            'message' => $error ? 'The verification email could not be sent.' : 'Verification link sent.',
            'debug_verification_url' => config('app.debug') ? $url : null,
            'mail_error' => $error,
        ], fn ($v) => $v !== null), $error ? 422 : 200);
    }

    /** GET /api/v1/auth/email/verify/{id}/{hash} (signed URL) */
    public function verifyEmail(Request $request, int $id, string $hash): JsonResponse
    {
        $user = User::find($id);
        if (! $user) {
            throw new HttpException(404, 'User not found.');
        }
        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            throw new HttpException(403, 'This verification link is invalid.');
        }
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return response()->json(['verified' => true, 'message' => 'Email verified.']);
    }

    /** POST /api/v1/auth/confirm-password { password } — re-authentication for sensitive actions. */
    public function confirmPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => 'required|string']);
        if (! Hash::check($data['password'], $request->user()->password)) {
            throw ValidationException::withMessages(['password' => 'That password is incorrect.']);
        }

        return response()->json(['confirmed' => true]);
    }

    /** POST /api/v1/auth/impersonate/{user} — super admin "Login as" (replaces the web route). */
    public function impersonate(Request $request, int $user): JsonResponse
    {
        // client confidentiality: only a support session the company granted, only as its owner account
        $ctx = new ApiContext($request->user());
        $target = User::find($user);
        if (! $target) {
            throw new HttpException(404, 'User not found.');
        }
        if ($target->type !== 'company') {
            throw new HttpException(403, 'Support sessions open the company owner account only, after the client grants support access.');
        }
        $session = \App\Api\SupportAccess::openSession($ctx, (int) $target->id);

        return response()->json(['token' => $session['token'], 'impersonated' => true, 'support' => true,
            'supportUntil' => $session['expiresAt']] + self::payloadFor($target));
    }

    /** True when the company's paid plan — or its trial — has run out (QA M1-B2 banner). */
    public static function planExpired(?object $company): bool
    {
        if (! $company || ! isSaas()) {
            return false;
        }
        if (in_array($company->is_trial, ['on', '1', 1, true], true) && $company->trial_expire_date) {
            return \Illuminate\Support\Carbon::parse($company->trial_expire_date)->endOfDay()->isPast();
        }

        return $company->plan_expire_date !== null
            && \Illuminate\Support\Carbon::parse($company->plan_expire_date)->endOfDay()->isPast();
    }

    public static function payloadFor(User $user): array
    {
        $ctx = new ApiContext($user);
        $company = $ctx->companyId ? DB::table('users')->where('id', $ctx->companyId)->first() : null;
        $plan = $company?->plan_id ? DB::table('plans')->where('id', $company->plan_id)->first() : null;
        $employee = DB::table('employees as e')
            ->leftJoin('departments as d', 'd.id', '=', 'e.department_id')
            ->leftJoin('designations as g', 'g.id', '=', 'e.designation_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->leftJoin('shifts as s', 's.id', '=', 'e.shift_id')
            ->where('e.user_id', $user->id)
            ->select('e.employee_id', 'd.name as department', 'g.name as designation', 'b.name as branch',
                's.name as shift', 's.start_time', 's.end_time')
            ->first();

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'type' => $user->type,
                'role' => $ctx->spaRole(),
                'roleLabel' => $ctx->roleLabel(), // active role name: Manager, HR, Accountant…
                // multi-role switching: home role, active role and everything selectable
                'defaultRole' => (string) $user->type,
                'activeRole' => $ctx->activeRole,
                'roles' => ActiveRole::available($user),
                'canClock' => ActiveRole::hasEmployeeProfile($user),
                // absolute URL so mobile/web clients can show the photo directly
                'avatar' => $user->avatar ? (str_starts_with($user->avatar, 'http') ? $user->avatar : url('storage/' . ltrim($user->avatar, '/'))) : null,
                'lang' => $user->lang ?? 'en',
                'employee' => $employee,
            ],
            'company' => $company ? [
                'id' => $company->id,
                'name' => $company->name,
                'plan' => $plan?->name,
                'planExpires' => $company->plan_expire_date,
                'planExpired' => self::planExpired($company),
                'state' => \App\Api\Tenants::state($company),
                'deletionDueAt' => $company->deletion_due_at ?? null,
                'people' => DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->count(),
            ] : null,
            'app' => [
                'name' => config('app.name'),
                'saas' => (bool) config('app.is_saas'),
                // environment separation: the SPA shows a badge outside production (local / dev / uat / staging)
                'env' => (string) config('app.env', 'production'),
            ],
        ];
    }
}
