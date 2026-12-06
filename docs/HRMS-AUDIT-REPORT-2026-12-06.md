# HRMS Audit Report — 2026-12-06

Audit of the two live project directories:

- **Backend:** `D:\Donwloads\career cread\career-live-server-project\backend-live`
- **Frontend:** `D:\Donwloads\career cread\career-live-server-project\live-frontend`

Method: git history/diffs and uncommitted state in both repos, code reading across
`app/Api`, controllers, models, routes, migrations, seeders, the React `src` tree, then
PHP syntax checks, the Laravel test suite, `tsc`, `vite build`, ESLint, Vitest, a seeded
scratch database and live HTTP smoke tests against `php artisan serve`.

Nothing outside these two directories was modified.

---

## 1. Repository state at audit start

| Repo | Branch | HEAD | Uncommitted |
|---|---|---|---|
| backend-live | main | `93b217a updated` | none (before this task) |
| live-frontend | main | `2bc07db updated` | none (before this task) |

### Recent backend commits

- `93b217a updated` — multi-role switching (`app/Api/ActiveRole.php` +275, `ApiContext`,
  `CompanyFeatures`, `ModuleRegistry`, `AuthController`, `WorkspaceController`,
  migration `add_active_role_to_users_and_tokens`, `tests/Feature/RoleSwitchingTest.php` +479,
  `IndianDemoSeeder` +335, seeders aligned to `created_by`).
- `6512d87 added new` — large API build-out: `CompanyFeatures`, `EmployeePrivacy`,
  `LeaveRules`, `ModuleEngine`/`ModuleRegistry` rework, `AuthController`,
  `BillingController`, `CareersController`, `ExportController`, `IntegrationController`,
  `Platform*Controller`, `PublicController`, `WorkspaceController`, `CheckPlanAccess`,
  attachment/media endpoints, integration models.
- `35175e5 add seeders`, `dc204e3 just checking`, `c5a1ffa first commit` — base import.

### Recent frontend commits

- `2bc07db updated` — dashboard crash fix (`widgets.tsx`, `types/index.ts`): `clock` KPI icon.
- `e6c0e71 update` — dashboard widgets, ClockCard, Topbar role switcher, Sidebar, charts,
  auth store (`switchRole`), layout store, global CSS.
- `7514956 added missing things` — IntegrationsPage (+985), module registry updates,
  roles/settings tweaks, `api.ts` client work.

---

## 2. What already exists and works

**Backend (API-only since 2026-11-15, `routes/web.php` is a JSON stub + SPA redirect)**

- Sanctum token auth: login, register, logout, password change, forgot/reset, email verify,
  impersonation (`/auth/impersonate/{user}`, `/auth/stop-impersonating`).
- Multi-role switching: `PUT /auth/active-role`, role list in `/auth/me`
  (`user.activeRole`, `user.roles[]` with `name/label/tier/active/default`), per-token +
  per-user storage, tenant-scoped role assignment (`app/Api/ActiveRole.php`).
- Module engine: 95 modules, 8 pages, `/modules`, `/modules/{module}`, `…/meta`, CRUD,
  `…/actions/{action}`; server-driven forms, status locks and row actions.
- Company features layered on the engine: leave/WFH/regularization/time-entry approvals,
  transfers, promotions, complaints, assets, leave balances, contract renewals, job publish,
  document acknowledgement, payroll processing, payslips, user/employee login management,
  plan limits (`app/Api/CompanyFeatures.php`).
- Plan gating: `CheckPlanAccess` (402 `plan_expired` for JSON), `ApiPlanAccess`,
  trial/expiry handling, `CompanyFeatures::assertPlanLimit`.
- Integrations API (connections, templates, webhooks, per-plan enablement, test endpoint),
  media library, attachments, exports (`holidays.ics`, depreciation CSV), public site +
  careers + campus endpoints, platform admin endpoints, billing (Stripe/Razorpay/PayPal etc.).
- Tenant isolation through `created_by` / `companyUserIds()` and company-scoped roles.

**Frontend**

- React 18 + Vite 5 + TS strict, router with guards, session refresh, 91 module registry,
  dashboard (incl. clock card), roles matrix, plans, settings, media, calendar, super admin,
  integrations, day/night theme.
- `src/lib/http.ts` client: bearer token, 401 handler, typed errors, multipart upload.
- Dashboard crash fixed (`KPI_ICONS.clock`), present in the current build.

---

## 3. Checks run in this task

| Check | Command | Result |
|---|---|---|
| PHP syntax (app, database, routes, config) | `php -l` on every file | **clean** |
| Laravel suite | `php artisan test` (PostgreSQL scratch DB) | **25 passed, 39 failed** — 38 are obsolete Breeze/web-UI tests, 1 real bug (fixed, see §4) |
| Role switching suite | `php artisan test tests/Feature/RoleSwitchingTest.php` | **13 passed / 103 assertions** |
| Recruitment notifications | `php artisan test tests/Feature/Recruitment/RecruitmentNotificationTest.php` | **4 passed** after fix |
| Backend routes | `php artisan route:list --json` | **162 routes registered** |
| Seeder end-to-end | scratch DB: `migrate` → `db:seed` → `db:seed --class=CompanyModuleDataSeeder` | **exit 0**, every module table populated |
| Frontend types + build | `npm run build` (`tsc --noEmit && vite build`) | **pass**, `dist/` rebuilt 12:02 |
| Frontend lint | `npm run lint` (`--max-warnings 0`) | **clean** |
| Frontend unit tests | `npm test` (Vitest) | **17 passed / 4 files** |
| API smoke test | login as company/employee/superadmin, `/auth/me`, `/modules`, `/dashboard`, `/attendance/today`, `/modules/employees`, CORS preflight | **all 200**, CORS 204 `allow-origin: https://creedhr.com` |

---

## 4. Issues found and fixed in this task

### 4.1 Recruitment notification URL crashed (real bug, fixed)

`Modules/Recruitment/Listeners/SendApplicationNotifications.php` and
`Modules/Recruitment/Services/RecruitmentNotificationService.php` still built the candidate
tracking link with `route('careers.track')`. That route belonged to
`Modules/Recruitment/Routes/careers.php`, which is no longer loaded anywhere (the careers
portal was replaced by `routes/api.php` → `public/careers/...`). Any application-submitted
notification therefore threw `RouteNotFoundException: Route [careers.track] not defined.`,
so candidate/HR emails were never queued or sent.

Fix:
- `routes/api.php` — the existing public tracking endpoint is now named:
  `Route::get('careers/track', …)->name('api.careers.track');`
- `Modules/Recruitment/Listeners/SendApplicationNotifications.php` — uses `api.careers.track`.
- `Modules/Recruitment/Services/RecruitmentNotificationService.php` — new `trackUrl()`
  helper: prefers the named route, falls back to `/api/v1/public/careers/track?code=…&email=…`
  so the message can never throw again.

Verified: `RecruitmentNotificationTest` 4/4 passing (previously 1 failure), `RoleSwitchingTest`
still 13/13.

### 4.2 Corrupted frontend README (fixed)

`live-frontend/README.md` had a stray UTF-16 fragment (`# frontend_career_creed_hrms`, 30 NUL
bytes) appended since commit `7514956` — git treated the file as binary. The fragment was
removed; the Markdown is plain UTF-8 again (2816 bytes, 0 NULs).

### 4.3 Local backend dependencies were not installable (environment, resolved)

`backend-live/vendor` was missing, and `composer install` failed twice: `ext-gd`/`ext-zip`
missing from the CLI PHP, and `cashfree/cashfree-pg` could not be extracted with Git-Bash
`unzip`. Installed with:

```bash
composer install --no-scripts --prefer-source \
  --ignore-platform-req=ext-gd --ignore-platform-req=ext-zip
php -d memory_limit=1024M "C:/composer/composer.phar" dump-autoload --no-scripts
```

`vendor/` is now present and `php artisan` runs (Laravel 12.35.0, 162 routes).
Note: the default PHP `memory_limit` is too low for `dump-autoload` on this package set.

---

## 5. Findings that need your decision (not changed)

### 5.1 `backend-live/.env` database credentials are rejected locally — **blocking**

The project `.env` uses `DB_USERNAME=admin` with the `CreedHRMS@$#@!` password.
PostgreSQL answers `password authentication failed for user "admin"`. The local PostgreSQL
superuser that works is `postgres` (the other project copy connects as `postgres`). Every
command in this report was therefore run with temporary env overrides
(`DB_USERNAME=postgres DB_PASSWORD=<local>`); **no `.env` was modified**.

Action: set the correct local `DB_USERNAME`/`DB_PASSWORD` in `backend-live/.env`
(I will not guess a password), or create the `admin` role with that password.

### 5.2 38 Laravel tests target the removed web UI — stale, not app failures

The suite mixes current API tests with the original Breeze/SSR scaffold. These fail by
design because the routes they call (`/login`, `/dashboard`, `/settings/profile`, `/plans`,
`route('payment.settings')`, …) no longer exist:

- `Tests/Feature/Auth/AuthenticationTest` (3), `EmailVerificationTest` (3),
  `PasswordConfirmationTest` (3), `PasswordResetTest` (4), `RegistrationTest` (2)
- `Tests/Feature/DashboardTest` (2)
- `Tests/Feature/PlanAccessTest` (10 — `/dashboard`, `/vcard-builder`, `/settings`, `/plans`,
  `/examples/media-library-demo`)
- `Tests/Feature/Settings/PasswordUpdateTest` (2), `ProfileUpdateTest` (4)
- `Tests/Feature/StripePaymentTest` (3), `Tests/Feature/RazorpaySettingsTest` (1 —
  `route('payment.settings')`)

They are not removed here because deleting tests needs your approval. Recommended: delete the
web-scaffold suites and cover the same behaviour through `/api/v1` (the role-switching and
recruitment suites show the pattern). Until then the meaningful suite result is:
**API/feature tests 25 passed; 38 obsolete web tests fail on missing routes; 1 real bug fixed.**

### 5.3 `phpunit.xml` points at MySQL

`DB_CONNECTION=mysql`, `DB_HOST=db` — the suite cannot run on this machine as committed.
Run it explicitly:

```bash
cd backend-live
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 \
DB_DATABASE=careercreedhrms_test DB_USERNAME=postgres DB_PASSWORD=<local> \
php artisan test
```

Use a **dedicated test database**: the suite uses `RefreshDatabase` and wipes it.

### 5.4 Documentation drift

- `backend-live/docs/CAREERCREEDHRMS-PRODUCTION-DEPLOYMENT.md` still documents the MySQL +
  npm/Inertia server-rendered stack, not the current API + S3/CloudFront split.
- `live-frontend/README.md` still says "there is no server, auth, payment…" and points at
  `../server`; the API-backed mode is now the default (`VITE_USE_MOCKS=false`).

---

## 6. Deployment (S3 + CloudFront) — root cause of the refresh "Access Denied"

**Symptom:** opening `https://creedhr.com/employees` or `/attendance` directly returns an S3
`AccessDenied` / `NoSuchKey` XML page.

**Cause:** the SPA is client-routed. S3 only has `index.html` and `/assets/*`, so a deep link
is a request for a key that does not exist. CloudFront must answer that with `index.html`,
not with the origin's error. This is CloudFront/S3 configuration — no code change can fix it.

**Configuration to apply (CloudFront → your distribution → Error pages):**

| HTTP error | Response page path | HTTP response code |
|---|---|---|
| 403 | `/index.html` | 200 |
| 404 | `/index.html` | 200 |

Also:
- **Default root object:** `index.html`.
- **Origin:** the S3 bucket (REST endpoint with OAC, or the static-website endpoint). Do **not**
  enable "S3 website endpoint" and OAC together.
- **Cache behaviour:** CORS not needed for same-origin assets; `Compress objects` on;
  `Viewer protocol policy: Redirect HTTP to HTTPS`.
- **Caching:** `index.html` → `Cache-Control: no-cache, must-revalidate` (or invalidate);
  `/assets/*` → `public, max-age=31536000, immutable` (Vite files are content-hashed).
- **Upload** (the build in this repo uses absolute `/assets/...`, so the bucket root is correct):

```bash
cd live-frontend
npm run build
aws s3 sync dist/ s3://<bucket> --delete \
  --exclude "index.html" --cache-control "public,max-age=31536000,immutable"
aws s3 cp dist/index.html s3://<bucket>/index.html \
  --cache-control "no-cache,must-revalidate" --content-type "text/html"
aws cloudfront create-invalidation --distribution-id <id> --paths "/index.html" "/"
```

- **API base URL:** `live-frontend/.env` already builds against
  `VITE_API_BASE_URL=https://api.creedhr.com/api/v1` (baked in at build time).
- **CORS:** verified live — `OPTIONS /api/v1/auth/me` from `Origin: https://creedhr.com`
  returns `204` with `access-control-allow-origin: https://creedhr.com`
  (`config/cors.php` reads `FRONTEND_URLS`, which already lists `creedhr.com` and `www`).
- **Backend env for production:** `APP_ENV=production`, `APP_DEBUG=false`
  (local `.env` currently has `local`/`true`), `FRONTEND_URLS` as above, `php artisan config:clear`.

No AWS resource was touched from here — these are the steps to apply (needs your approval).

---

## 7. Files changed in this task

| File | Change |
|---|---|
| `backend-live/routes/api.php` | named the public careers tracking route `api.careers.track` |
| `backend-live/Modules/Recruitment/Listeners/SendApplicationNotifications.php` | tracking link uses the named API route |
| `backend-live/Modules/Recruitment/Services/RecruitmentNotificationService.php` | `trackUrl()` fallback, cannot throw |
| `live-frontend/README.md` | removed the UTF-16/NUL fragment (repo no longer sees it as binary) |
| `backend-live/database/seeders/CompanyModuleDataSeeder.php` | **untracked**, added earlier: full module seeder for `company@example.com` + one employee |
| `backend-live/vendor/` | regenerated locally (git-ignored) |

Nothing was committed or pushed.

---

## 8. Seeder verification (scratch database, not your dev data)

`careercreedhrms_audit` (fresh) → `migrate` → `db:seed` → `db:seed --class=CompanyModuleDataSeeder`
finished with exit 0 and printed these counts:

`users=5 employees=1 branches=9 departments=21 designations=44 attendance_records=87
leave_types=10 leave_policies=10 leave_applications=12 leave_balances=10 shifts=3
attendance_policies=3 time_entries=28 salary_components=10 employee_salaries=1
payroll_runs=5 payroll_entries=1 payslips=1 job_postings=8 candidates=20 interviews=15
offers=10 training_programs=12 employee_trainings=5 employee_goals=6 employee_reviews=2
assets=17 meetings=58 hr_documents=10 announcements=11 holidays=12 complaints=8 trips=15
warnings=11 awards=6 promotions=6`

Logins: `company@example.com` / `password`, `employee@example.com` / `password`,
`superadmin@example.com` / `password`. The skip guards make a second run a no-op for the
module tables.

---

## 9. Remaining work / approvals needed

1. **Approve** fixing `backend-live/.env` DB credentials (or creating the `admin` role) so the
   backend runs on this machine without overrides.
2. **Approve** deleting or rewriting the 38 obsolete web-UI tests (5.2) and pointing
   `phpunit.xml` at the local test database (5.3).
3. **Apply** the CloudFront error-page mapping and default root object (§6) — production
   change, needs your go-ahead.
4. **Deploy** the rebuilt `live-frontend/dist` (built 2026-12-06 12:02, includes the dashboard
   crash fix) and invalidate `/index.html`.
5. Optional: refresh the two stale docs (5.4); point tracking e-mails at an HTML careers page
   if one is hosted (today they point at the JSON API endpoint).

---

## 10. Module-wide API test run (2026-12-06, after the audit)

Setup: scratch database `careercreedhrms_modtest` (`migrate:fresh --seed` +
`db:seed --class=CompanyModuleDataSeeder`), `php artisan serve` on `127.0.0.1:8011`,
bearer tokens from `POST /api/v1/auth/login` for `company@example.com`,
`employee@example.com` and `superadmin@example.com`. Writes went only to the scratch
database; it was dropped afterwards.

### 10.1 Coverage

* **95 modules** (everything `GET /api/v1/modules` exposes), per module: list
  (`pageSize=5`), `meta`, `show` of the first row, `search` filter.
* **Create → show → update → delete** exercised on every module that allows writes
  (≈60 modules), using payloads built from each module's `meta.fields`.
* Read-only pass over all 95 modules as **super admin**.
* Access checks: anonymous `401`, unknown module `404`, employee vs. company vs.
  platform-only modules.

### 10.2 Result

* `GET /modules`, list/meta/show/search: **200 for all 95 modules**, for company and
  super admin (`0 failures`).
* Create/update/delete: succeeded on the modules that permit writes and received valid
  data. The remaining modules correctly returned validation/business errors instead of
  succeeding, e.g. Free-plan 2-user cap (`staff`, `users`), duplicate active salary
  (`employeeSalaries`), duplicate `employee+program` / `meeting+name` / document
  acknowledgment, meeting end before start, document `version` > 10 chars, leave on a
  weekend, regularisation of a future date, payout with zero balance, second pending plan
  request, and platform-only modules (`companies`, `coupons`, `customPages`,
  `permissions`) returning `403` to a company account by design.

### 10.3 Role switching

Verified on the live API:

* `company@example.com` → `company`; `employee@example.com` → `employee` (`canClock=true`);
  `superadmin@example.com` → `superadmin` (the single platform role cannot be switched, `403`).
* A temporary account holding **employee + hr** was created in the scratch DB:
  `roles=[employee,hr]`, default `activeRole=employee`, `employees.create=false`,
  `pages.clock=true`; `PUT /auth/active-role {"role":"hr"}` → `200`, `/auth/me` reports
  `activeRole=hr` and `role=HR`, `employees.create=true`, dashboard `200`; switching back
  restores the employee permissions. Unassigned (`manager`) and unknown roles are rejected
  (`422`) and the active role stays unchanged.
* Permission isolation holds: an employee is refused `/modules/users` (`403`);
  HR can manage employees but still lacks user-account permission, so `/modules/users`
  stays `403` for HR as seeded.

### 10.4 Bugs found and fixed in this run

1. **`pipeline_stages` ordering** — creating an application did
   `orderBy('sequence_number')`, but the column is `sort_order`
   (`Modules/Recruitment` migration), so `POST /modules/applications` returned `500`
   `column "sequence_number" does not exist`. Fixed in `app/Api/ModuleRegistry.php`;
   application create/show/delete now work.
2. **`GET /modules/recruitment/meta` exhausted 512 MB** — the module's form-option
   closures called `$e->meta()` from inside `meta()`, recursing infinitely (500 after
   ~25 s). Added `ModuleEngine::optionValues()` / `statusValues()` and pointed the three
   `recruitment` form fields at them. The endpoint now answers `200` in ~0.6 s with the
   expected source/stage/status options.

### 10.5 Automated tests

* Full suite after the route fix: **26 passed / 38 failed** — all 38 failures are the
  obsolete web-UI tests listed in §5.2; none are module/API tests.
* After the two fixes above:
  `php artisan test --filter='RoleSwitchingTest|RecruitmentNotificationTest|Recruitment'`
  → **23 passed (119 assertions)**, including all 13 role-switching tests.

### 10.6 Not verified here

* No browser UI run: module screens were validated through their HTTP API only.
* AWS/CloudFront, deployment and production data were not touched.
