<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public const BLOCKED_STATUSES = ['inactive', 'suspended', 'terminated', 'resigned', 'disabled'];

    /**
     * POST /api/v1/auth/register { name, email, password, password_confirmation, referral_code? }
     * Public company self-registration (QA M1-B1), as the old RegisteredUserController::store(): a company
     * account on the default plan with its default roles/settings. Returns a token unless email
     * verification is switched on, in which case the verification email is sent and no token is issued.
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
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255',
            'password' => ['required', 'confirmed', \Illuminate\Validation\Rules\Password::min(8)],
            'referral_code' => 'nullable|string|max:50',
        ]);
        if (User::whereRaw('lower(email) = lower(?)', [$data['email']])->exists()) {
            throw ValidationException::withMessages(['email' => 'This email is already registered.']);
        }

        $user = DB::transaction(function () use ($data) {
            $user = new User();
            $user->name = trim($data['name']);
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
            $plan = DB::table('plans')->where('is_default', true)->first();
            if ($plan) {
                $user->plan_id = $plan->id;
                $user->plan_expire_date = \App\Api\Billing::expiryFor($plan, false);
                $user->plan_is_active = 1;
            }
            $verify = DB::table('settings')->where('user_id', 1)->where('key', 'emailVerification')->value('value');
            $user->email_verified_at = in_array($verify, ['1', 'on', 'true'], true) ? null : now();
            $user->save();
            defaultRoleAndSetting($user);

            return $user;
        });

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

        // QA M4-B1: only inactive/suspended/terminated accounts are locked out; on_leave / probation still sign in
        if (in_array(strtolower((string) ($user->status ?? 'active')), self::BLOCKED_STATUSES, true)) {
            throw ValidationException::withMessages(['email' => 'This account is not active. Contact your administrator.']);
        }
        if ($user->type !== 'superadmin' && $user->type !== 'company' && (int) ($user->is_enable_login ?? 1) === 0) {
            throw ValidationException::withMessages(['email' => 'Login is disabled for this account.']);
        }

        $token = $user->createToken($data['device'] ?? 'spa')->plainTextToken;
        DB::table('users')->where('id', $user->id)->update(['last_login_at' => now()]); // QA M3-B3

        return response()->json(['token' => $token] + self::payloadFor($user));
    }

    /** GET /api/v1/auth/me */
    public function me(Request $request): JsonResponse
    {
        return response()->json(self::payloadFor($request->user()));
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
                'role' => $ctx->roleLabel(),  // QA M2-B4: the real role name (Manager, HR, Accountant…)
                'tier' => $ctx->spaRole(),     // SPA permission tier: Super Admin / Company Admin / HR / Employee
                'roleLabel' => $ctx->roleLabel(),
                'avatar' => $user->avatar,
                'lang' => $user->lang ?? 'en',
                'employee' => $employee,
            ],
            'company' => $company ? [
                'id' => $company->id,
                'name' => $company->name,
                'plan' => $plan?->name,
                'planExpires' => $company->plan_expire_date,
                'planExpired' => \App\Api\Billing::expired($company),
                'people' => DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->count(),
            ] : null,
            'app' => [
                'name' => config('app.name'),
                'saas' => (bool) config('app.is_saas'),
            ],
        ];
    }
}
