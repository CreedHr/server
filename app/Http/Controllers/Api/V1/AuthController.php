<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ActiveRole;
use App\Api\ApiContext;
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
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'device' => 'nullable|string|max:100',
        ]);

        $throttle = 'login:' . strtolower($data['email']) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($throttle, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Too many login attempts. Try again in ' . RateLimiter::availableIn($throttle) . ' seconds.',
            ]);
        }

        $user = User::whereRaw('lower(email) = lower(?)', [$data['email']])->first();
        if (! $user || ! $user->password || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($throttle, 60);
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }
        RateLimiter::clear($throttle);

        // Employment status (on_leave, probation) is not an account status: only a blocked
        // account is refused here.
        if (in_array(strtolower((string) ($user->status ?? 'active')), ['inactive', 'suspended', 'disabled'], true)) {
            throw ValidationException::withMessages(['email' => 'This account is not active. Contact your administrator.']);
        }
        if ($user->type !== 'superadmin' && $user->type !== 'company' && (int) ($user->is_enable_login ?? 1) === 0) {
            throw ValidationException::withMessages(['email' => 'Login is disabled for this account.']);
        }

        $newToken = $user->createToken($data['device'] ?? 'spa');
        // keep the role the person last used (per-user preference), without moving other sessions
        ActiveRole::primeSession($user, $newToken->accessToken);
        $token = $newToken->plainTextToken;

        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'last_login_at')) {
            $user->forceFill(['last_login_at' => now()])->saveQuietly();
        }

        return response()->json(['token' => $token] + self::payloadFor($user));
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
            abort(404);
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
        $plan = ! empty($data['plan'])
            ? DB::table('plans')->whereRaw('lower(name) = lower(?)', [$data['plan']])->first()
            : DB::table('plans')->where('is_default', true)->orderBy('price')->first();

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
            // free plans do not expire (QA M1-B5)
            $user->plan_expire_date = (float) $plan->price > 0
                ? ($plan->duration === 'yearly' ? now()->addYear() : now()->addMonth())
                : null;
        }
        $user->save();

        defaultRoleAndSetting($user);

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

        return response()->json(['token' => $token] + self::payloadFor($user->fresh()), 201);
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

        ActiveRole::apply($user, (string) $data['role']);

        return response()->json(self::payloadFor($user));
    }

    /** POST /api/v1/auth/logout */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['ok' => true]);
    }

    /** PATCH /api/v1/auth/password { current_password, password, password_confirmation } */
    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Current password is incorrect.']);
        }
        $user->password = Hash::make($data['password']);
        $user->save();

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

        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => Hash::make($password)])->save();
            $user->tokens()->delete();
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
        $ctx = new ApiContext($request->user());
        if (! $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }
        $target = User::find($user);
        if (! $target) {
            throw new HttpException(404, 'User not found.');
        }
        if ($target->type === 'superadmin') {
            throw ValidationException::withMessages(['user' => 'You cannot impersonate another super admin.']);
        }

        $token = $target->createToken('impersonated-by:' . $request->user()->id, ['*'], now()->addHours(4))->plainTextToken;

        return response()->json(['token' => $token, 'impersonated' => true] + self::payloadFor($target));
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
                'people' => DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->count(),
            ] : null,
            'app' => [
                'name' => config('app.name'),
                'saas' => (bool) config('app.is_saas'),
            ],
        ];
    }
}
