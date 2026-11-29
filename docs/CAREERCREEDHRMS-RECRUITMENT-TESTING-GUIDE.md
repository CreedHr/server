# CareerCreedHRMS Recruitment Module — Testing Guide

This guide explains how to load demo hiring data and walk through the full recruitment (ATS) process in CareerCreedHRMS.

---

## 1. Load test data

Recruitment seeders are **not** included in the default non-demo install. Load them with:

```bash
# Inside Docker (recommended)
docker exec laravel_app php artisan db:seed --class=RecruitmentTestDataSeeder

# Or on the host if PHP/DB are configured locally
php artisan db:seed --class=RecruitmentTestDataSeeder
```

### What gets created

| Area | Sample data |
|------|-------------|
| **Setup** | Job categories, types, locations, candidate sources |
| **Requisitions** | ~15 roles across IT, Sales, HR, Finance, Ops, Customer Service (Draft / Pending / Approved / On Hold) |
| **Postings** | Published & draft jobs linked to approved requisitions |
| **Candidates** | 20 applicants in stages: New, Screening, Interview, Offer, Hired, Rejected |
| **Interviews** | Scheduled/completed interviews with feedback |
| **Assessments** | Pass/fail/pending skill tests |
| **Offers** | Draft/sent/accepted offers for offer-stage candidates |
| **Onboarding** | Checklists + onboarding records for hired candidates |
| **Enterprise ATS** | Default hiring pipeline, kanban applications, vendors, stage history |

The seeder is **idempotent** for most records (skips duplicates by email/code). Safe to re-run after partial failures.

### Prerequisites

These must exist before seeding (normal fresh install already has them):

- Company account: `company@example.com`
- HR user: `hr@example.com`
- Manager: `manager@example.com`
- Password for all demo users: **`password`**

If no company exists, run first:

```bash
php artisan db:seed --class=DefaultSuperAdminSeeder
php artisan db:seed --class=DefaultCompanySeeder
php artisan db:seed --class=DefaultCompanyUserSeeder
```

---

## 2. Test accounts

| Role | Email | Use for |
|------|-------|---------|
| Company admin | `company@example.com` | Full recruitment access, settings |
| HR | `hr@example.com` | Day-to-day hiring operations |
| Manager | `manager@example.com` | Requisition approval (where configured) |
| Super admin | `superadmin@example.com` | SaaS admin (not tenant hiring data) |

---

## 3. Navigation (HR panel)

After login, open **Recruitment** in the sidebar:

| Menu item | URL path | Purpose |
|-----------|----------|---------|
| Job Categories | `/hr/recruitment/job-categories` | Classify roles |
| Job Requisitions | `/hr/recruitment/job-requisitions` | Headcount requests |
| Job Types | `/hr/recruitment/job-types` | Full-time, contract, remote |
| Job Locations | `/hr/recruitment/job-locations` | Office / remote locations |
| Job Postings | `/hr/recruitment/job-postings` | Live job ads |
| Candidate Sources | `/hr/recruitment/candidate-sources` | LinkedIn, referral, etc. |
| Candidates | `/hr/recruitment/candidates` | Legacy candidate list |
| **Applications** | `/hr/recruitment/applications` | Enterprise ATS applicant list |
| **Pipelines** | `/hr/recruitment/pipelines` | Kanban stage configuration |
| Interview Types | `/hr/recruitment/interview-types` | HR, technical, panel |
| Interview Rounds | `/hr/recruitment/interview-rounds` | Rounds per job |
| Interviews | `/hr/recruitment/interviews` | Schedule & track interviews |
| Interview Calendar | `/hr/recruitment/interviews/calendar` | Calendar view |
| Interview Feedback | `/hr/recruitment/interview-feedback` | Evaluator scores |
| Candidate Assessments | `/hr/recruitment/candidate-assessments` | Tests / assignments |
| Offer Templates | `/hr/recruitment/offer-templates` | Offer letter templates |
| Offers | `/hr/recruitment/offers` | Compensation offers |
| Onboarding Checklists | `/hr/recruitment/onboarding-checklists` | New hire tasks |
| Checklist Items | `/hr/recruitment/checklist-items` | Tasks inside checklists |
| Candidate Onboarding | `/hr/recruitment/candidate-onboarding` | Active onboardings |
| Vendors | `/hr/recruitment/vendors` | Agency partners |
| Analytics | `/hr/recruitment/analytics/dashboard` | Hiring metrics |

### Public career portal

| Page | URL |
|------|-----|
| Job board | `/careers` |
| Job detail + apply | `/careers/jobs/{slug}` |
| Application tracking | `/careers/track` |

Published postings from the seeder appear on `/careers`.

---

## 4. End-to-end hiring flow

```mermaid
flowchart TD
    A[1. Job Requisition] --> B[2. Approval]
    B --> C[3. Job Posting]
    C --> D[4. Application]
    D --> E[5. Pipeline / Screening]
    E --> F[6. Interviews]
    F --> G[7. Assessments]
    G --> H[8. Offer]
    H --> I[9. Onboarding]
    I --> J[10. Hired]
```

### Stage 1 — Job requisition

**Where:** Recruitment → Job Requisitions  
**Goal:** Manager/HR requests a new hire.

1. Create requisition with title, department, headcount, budget, skills.
2. Status starts as **Draft**.
3. Submit for approval → **Pending** (enterprise) or **Pending Approval** (legacy).
4. Approver sets status to **Approved**, **Rejected**, **On Hold**, or **Closed**.

**Seeded examples:** Senior Software Developer (Approved), DevOps Engineer (Pending), Financial Analyst (On Hold).

### Stage 2 — Job posting

**Where:** Recruitment → Job Postings  
**Goal:** Turn approved requisition into a public/internal job ad.

1. Create posting from approved requisition.
2. Set type, location, salary range, description.
3. **Publish** → status **Published**, visible on `/careers`.
4. **Unpublish** or **Close** when filled.

**Enterprise fields:** hiring pipeline, SEO slug, work mode (remote/hybrid/onsite), openings count.

### Stage 3 — Application

**Paths:**

- **Public:** Candidate applies on `/careers/jobs/{slug}`.
- **Internal:** HR adds candidate under Recruitment → Candidates or Applications.

Creates:

- `candidate_profiles` — person master record
- `recruitment_applications` — application linked to job + pipeline
- `candidates` — legacy record (kept in sync)

Initial status: **Applied** (first pipeline stage).

### Stage 4 — Pipeline & screening

**Where:** Recruitment → Applications (list) or Pipelines → Kanban  
**Goal:** Move applicants through hiring stages.

Default pipeline stages (seeded):

| Order | Stage | Type |
|-------|-------|------|
| 1 | Applied | applied |
| 2 | Screening | screening |
| 3 | Interview | interview |
| 4 | Offer | offer |
| 5 | Hired | hired |
| 6 | Rejected | rejected |

**Actions:**

- Drag card on kanban or use **Move stage**.
- **Reject** with reason → terminal rejected stage.
- Each move writes `application_stage_history`.

**Seeded candidate spread:**

| Status | Count (approx) | Example names |
|--------|----------------|---------------|
| Hired | 10 | Rajesh Kumar, Priya Sharma, … |
| Offer | 2 | Karan Mehta, Swati Bansal |
| Interview | 2 | Pooja Iyer, Manish Gupta |
| Screening | 2 | Deepika Rao, Arun Krishnan |
| New / Applied | 3 | Sanjay Verma, Rahul Jain, Ravi Tiwari |
| Rejected | 1 | Neha Kapoor |

### Stage 5 — Interviews

**Where:** Interview Rounds → Interviews → Interview Calendar  
**Goal:** Schedule and evaluate candidates.

1. Define **interview rounds** per job posting (sequence).
2. Schedule **interview** (type, date, interviewers, round).
3. Status: Scheduled → Completed / Cancelled / Rescheduled / No-show.
4. Submit **interview feedback** (ratings + recommendation: Strong Hire → Strong Reject).

Seeded data includes completed interviews with feedback for interview-stage and hired candidates.

### Stage 6 — Assessments (optional)

**Where:** Recruitment → Candidate Assessments  
**Goal:** Technical/aptitude tests outside interviews.

Fields: assessment name, score, pass/fail/pending, conductor, date.

### Stage 7 — Offer

**Where:** Recruitment → Offers (+ Offer Templates)  
**Goal:** Formal job offer with approval workflow.

1. Create offer from template (compensation, start date, expiry).
2. Enterprise flow: **Draft** → submit → **Pending Approval** → **Approved** → **Released**.
3. Candidate **Accepts** or **Rejects** (legacy: Sent / Accepted / Declined / Expired).

Seeded offers exist for candidates in **Offer** and **Hired** status.

### Stage 8 — Onboarding

**Where:** Onboarding Checklists → Candidate Onboarding  
**Goal:** Pre-joining tasks after offer acceptance.

1. Default checklist with items (IT setup, documents, orientation).
2. Assign checklist to hired candidate with buddy employee.
3. Status: Pending → In Progress → Completed.

Seeded onboarding records link to hired candidates.

### Stage 9 — Hire complete

When application reaches **Hired**:

- `recruitment_applications.status` = Hired
- `hired_at` timestamp set
- Legacy `candidates.status` = Hired
- Onboarding can begin

---

## 5. Suggested test scenarios

### Scenario A — Full pipeline (HR user)

1. Login as `hr@example.com`.
2. Open **Applications → Kanban** for the default pipeline.
3. Pick candidate **Sanjay Verma** (Applied) → move to Screening → Interview.
4. Open **Interviews** → confirm scheduled interview.
5. Add feedback → move to Offer on kanban.
6. Open **Offers** → review/create offer → release.
7. Move to **Hired** → verify **Candidate Onboarding** record.

### Scenario B — Public apply

1. Logout → visit `/careers`.
2. Open a published job → submit application form.
3. Login as HR → **Applications** → confirm new application in **Applied**.
4. Track on `/careers/track` (if enabled for that flow).

### Scenario C — Requisition approval

1. Open **Job Requisitions** → find **DevOps Engineer** (Pending).
2. Approve requisition.
3. Create/publish posting from it.
4. Confirm job on career portal.

### Scenario D — Reject candidate

1. Kanban → open **Neha Kapoor** (Rejected) as reference.
2. Or move any Applied candidate → Reject with reason.
3. Confirm stage history and status on application detail page.

### Scenario E — Analytics

1. Open **Recruitment → Analytics**.
2. Verify counts align with seeded applications, interviews, offers.

---

## 6. Status reference

### Application (enterprise)

`Applied` → `Screening` → `Interview` → `Offer` → `Hired` | `Rejected` | `Withdrawn`

### Candidate (legacy UI)

`New` → `Screening` → `Interview` → `Offer` → `Hired` | `Rejected`

### Requisition

`Draft` → `Pending` → `Approved` | `Rejected` | `On Hold` | `Closed`

### Job posting

`Draft` → `Published` → `Closed` | `Unpublished`

### Offer (enterprise)

`Draft` → `Pending Approval` → `Approved` → `Released` → `Accepted` | `Rejected` | `Expired`

---

## 7. Troubleshooting

| Issue | Fix |
|-------|-----|
| Recruitment menu missing | Login as `company@example.com` or `hr@example.com`; ensure permissions seeded |
| Empty applications kanban | Run `RecruitmentTestDataSeeder` then `EnterpriseRecruitmentSeeder` |
| No departments for requisitions | Seeder runs `BranchSeeder` + `DepartmentSeeder` automatically |
| Careers page empty | Publish at least one job posting (`is_published = true`) |
| Module tables missing | `php artisan migrate` |

### Re-sync ATS only (after legacy seed)

```bash
php artisan db:seed --class=EnterpriseRecruitmentSeeder
```

---

## 8. Related files

| Item | Path |
|------|------|
| Test data seeder | `database/seeders/RecruitmentTestDataSeeder.php` |
| Enterprise sync | `database/seeders/EnterpriseRecruitmentSeeder.php` |
| Module README | `Modules/Recruitment/README.md` |
| Web routes (legacy) | `routes/web.php` (hr/recruitment/*) |
| Web routes (ATS) | `Modules/Recruitment/Routes/web.php` |
| Career portal | `Modules/Recruitment/Routes/careers.php` |

---

## 9. Quick command reference

```bash
# Full recruitment demo data
php artisan db:seed --class=RecruitmentTestDataSeeder

# Permissions only
php artisan db:seed --class=RecruitmentPermissionSeeder

# ATS sync (pipelines + applications from existing candidates)
php artisan db:seed --class=EnterpriseRecruitmentSeeder

# Run recruitment module tests
php artisan test --filter=Recruitment
```
