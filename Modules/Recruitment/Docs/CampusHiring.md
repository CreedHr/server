# Campus Hiring Module — User Guide

End-to-end campus recruitment: colleges → drives → public applications → pipeline → interviews → offers → convert to employee → analytics.

---

## 0. Prerequisites (one-time setup)

**Permissions** (Settings → Roles & Permissions):

- `recruitment.manage_campus` — colleges, drives, kanban, interviews, offers, analytics
- `recruitment.convert_employee` — converting a selected candidate into an employee

**Seed demo data (optional, to explore):**

```bash
docker exec laravel_app php artisan db:seed --class=Database\\Seeders\\CampusHiringSeeder
```

Creates the **"Campus Hiring" pipeline** (11 stages), 5 demo colleges, and 2 demo drives.

**Run the queue worker** (so notification emails actually send):

```bash
docker exec laravel_app php artisan queue:work
```

After login, everything lives under the sidebar: **Recruitment → Campus Drives / Colleges / Campus Analytics**.

---

## Step 1 — Add Colleges

Sidebar → **Recruitment → Colleges** (`/hr/recruitment/colleges`)

1. Click **Add College**.
2. Fill in: **Name**, **Tier** (A/B/C), and the geographic hierarchy — **Country → State → Zone → HQ Name → Campus**, plus contact details (placement officer, email, phone).
3. Save.

> Colleges are the master list you attach drives to. Use the filters (zone/state/tier) to manage large lists.

---

## Step 2 — Create a Campus Drive

Sidebar → **Recruitment → Campus Drives** (`/hr/recruitment/campus-drives`)

1. Click **Add Drive**.
2. Set: **Title**, **College** (from Step 1), **drive date**, **application deadline**, target roles, eligibility (degree, branch, min %), package/CTC, and number of openings.
3. Save → the drive starts in **Draft** status.
4. Open the drive (**View**). On the dashboard, use the status button to move **Draft → Published** when ready to accept applications.

---

## Step 3 — Share the Public Application Link

On the **drive dashboard** (`/hr/recruitment/campus-drives/{id}`):

1. Copy the **public application link**: `https://your-domain/campus/apply/{token}`
2. Or download/scan the **QR code** to print on posters / share with the campus.
3. If a link leaks, click **Regenerate Token** to invalidate the old URL.

> The link is **no-login** — students apply directly.

---

## Step 4 — Candidates Apply (public form)

Anyone with the link visits `/campus/apply/{token}` and fills:

- Personal details (name, email, mobile)
- Education (qualification, college, %/CGPA, year)
- Skills + **resume** upload (and optional photo)
- Declaration → **Submit**

On submit the system creates the candidate profile, an application (status **Applied**), emails an acknowledgement, and notifies HR. The candidate sees a **success page**.

---

## Step 5 — Work the Pipeline (Kanban)

Drive dashboard → **Open Kanban** → `/hr/recruitment/campus-drives/{id}/kanban`

1. Each column is a pipeline stage (Applied → Shortlisted → Interview rounds → Selected → Offer → Joined…).
2. **Drag a candidate card** between columns to move stages — updates status and logs history automatically.
3. To reject, drag to **Rejected** (or use the card's reject action) and enter a reason.

---

## Step 6 — Schedule Interviews & Collect Feedback

Drive → **Interviews** (`/hr/recruitment/campus-drives/{id}/interviews`)

1. Click **Schedule** on a candidate.
2. Set **round name** (e.g., Technical Round 1), **mode** (online / offline / telephonic), date/time, panel/interviewers, and meeting link.
3. Save → candidate gets an interview email.
4. After the interview, click **Feedback** → fill the **scorecard** (ratings + recommendation) → submit.
5. Use the status action to mark the interview **Completed** and set the **result** (pass/fail), which feeds back into the Kanban stage.

---

## Step 7 — Generate & Release Offers

Drive → **Offers** (`/hr/recruitment/campus-drives/{id}/offers`)

1. Click **Create Offer** for a selected candidate → enter designation, CTC, joining date, etc.
2. The offer follows the standard approval chain. Once approved, use the quick action **Release** to send the offer letter.
3. The candidate's response is tracked — mark **Accepted** or **Declined** from the same table.

---

## Step 8 — Convert to Employee

Offers page (requires `recruitment.convert_employee`):

1. For a candidate with an **accepted** offer, click **Convert to Employee**.
2. Fill the onboarding form: **login credentials**, **branch, department, designation, shift, attendance policy**, **joining date**, and employment type.
3. Confirm → the system:
   - Creates a **User** (employee role) and an **Employee** record with auto-generated ID (e.g., `EMP-37-0001`)
   - Moves the application to **Hired / Joined**
   - Confirms the offer's joining date
   - Emails a **welcome** message with the employee ID and joining date

The new hire now appears in the regular **Employees / Attendance / Payroll** modules.

---

## Step 9 — Track Analytics

Sidebar → **Recruitment → Campus Analytics** (`/hr/recruitment/campus-analytics`)

- **KPI cards:** drives, colleges, applicants, interviews, offers, joined, **conversion rate**, **offer rate**
- **Overall funnel:** Applied → Screening → Interview → Offer → Hired → Rejected
- **Top colleges** (applicants vs. joined), and **by-zone / by-state** breakdowns
- Use the **Zone / State filters** to slice the data

---

## Workflow at a glance

| Stage | Where | Status |
|-------|-------|--------|
| Add colleges | Colleges page | — |
| Create + publish drive | Campus Drives | Draft → Published |
| Share link / QR | Drive dashboard | — |
| Student applies | `/campus/apply/{token}` | Applied |
| Screen & move | Kanban | Shortlisted → … |
| Interview + feedback | Interviews | Interview |
| Offer + release | Offers | Offer Sent → Accepted |
| Convert | Offers → Convert | Hired / Joined |
| Monitor | Campus Analytics | — |

---

## Notes

- Notifications (acknowledgement, HR alert, interview, offer, welcome) are **queued** — keep `queue:work` running in production.
- Test/example email domains (`@example.com`, `@test.local`, `@example.org`, `@localhost`) are intentionally skipped. Use real domains to see emails delivered.

---

## Route reference

**HR (auth + `recruitment.manage_campus`)**

| Name | Method | URI |
|------|--------|-----|
| `hr.recruitment.colleges.index` | GET | `/hr/recruitment/colleges` |
| `hr.recruitment.colleges.store` | POST | `/hr/recruitment/colleges` |
| `hr.recruitment.campus-drives.index` | GET | `/hr/recruitment/campus-drives` |
| `hr.recruitment.campus-drives.show` | GET | `/hr/recruitment/campus-drives/{drive}` |
| `hr.recruitment.campus-drives.kanban` | GET | `/hr/recruitment/campus-drives/{drive}/kanban` |
| `hr.recruitment.campus-drives.interviews` | GET | `/hr/recruitment/campus-drives/{drive}/interviews` |
| `hr.recruitment.campus-drives.offers` | GET | `/hr/recruitment/campus-drives/{drive}/offers` |
| `hr.recruitment.campus-drives.convert` | POST | `/hr/recruitment/campus-drives/{drive}/convert` *(+`recruitment.convert_employee`)* |
| `hr.recruitment.campus-drives.analytics` | GET | `/hr/recruitment/campus-analytics` |
| `hr.recruitment.campus-drives.regenerate-token` | POST | `/hr/recruitment/campus-drives/{drive}/regenerate-token` |

**Public (no login)**

| Name | Method | URI |
|------|--------|-----|
| `campus.apply.show` | GET | `/campus/apply/{token}` |
| `campus.apply.submit` | POST | `/campus/apply/{token}` |
| `campus.apply.success` | GET | `/campus/apply/{token}/success` |
