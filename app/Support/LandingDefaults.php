<?php

namespace App\Support;

/**
 * Default landing-page content for Career Creed HRMS (India). Same structure the super admin edits in
 * Settings → Landing page (sections + section_order + section_visibility).
 *
 * Testimonials ship EMPTY and hidden on purpose: only real customer quotes should appear on the site.
 */
class LandingDefaults
{
    public const HERO_TITLE = 'HR that runs itself, built for Indian teams';

    public static function config(): array
    {
        return [
            'sections' => [
                ['key' => 'header', 'cta_text' => 'Start free trial', 'secondary_cta' => 'Sign in',
                    'links' => [['name' => 'Product', 'href' => '#product'], ['name' => 'Features', 'href' => '#features'], ['name' => 'Pricing', 'href' => '#pricing'], ['name' => 'FAQ', 'href' => '#faq']]],
                ['key' => 'hero', 'title' => self::HERO_TITLE,
                    'subtitle' => 'Attendance, leave, payroll with PF / ESIC / PT / TDS, performance and assets — one platform your HR team, managers and employees actually enjoy using.',
                    'primary_button_text' => 'Start free trial', 'secondary_button_text' => 'See how it works',
                    'badge' => 'New: statutory payroll for every Indian state',
                    'stats' => [['value' => '15 min', 'label' => 'to set up a company'], ['value' => '100%', 'label' => 'India statutory ready'], ['value' => '24×7', 'label' => 'web, mobile & biometric']]],
                ['key' => 'features', 'title' => 'Everything HR, in one calm place',
                    'description' => 'Each module works on its own and shares one employee record, so nothing is typed twice.',
                    'features' => [
                        ['title' => 'Attendance & shifts', 'description' => 'Web, mobile and biometric punches, geofencing, rosters, overtime and month locks.', 'icon' => 'clock'],
                        ['title' => 'Leave management', 'description' => 'Policies with accrual, carry forward, sandwich rule, comp off and a full ledger.', 'icon' => 'calendar'],
                        ['title' => 'Payroll & compliance', 'description' => 'Salary structures, PF, ESIC, PT, LWF, TDS with both regimes, payslips and challans.', 'icon' => 'indian-rupee'],
                        ['title' => 'Performance', 'description' => 'Goals, self / manager / skip-level reviews, 360° feedback, calibration and PIPs.', 'icon' => 'trending-up'],
                        ['title' => 'Travel & expenses', 'description' => 'Trips, advances, receipts, policy checks and multi-level approvals to reimbursement.', 'icon' => 'plane'],
                        ['title' => 'Assets', 'description' => 'Allocation, requests, maintenance, depreciation and exit recovery.', 'icon' => 'laptop'],
                    ]],
                ['key' => 'why_choose_us', 'title' => 'Why teams switch to Career Creed', 'subtitle' => 'Made for how Indian companies really work.',
                    'reasons' => [
                        ['title' => 'Statutory, not an add-on', 'description' => 'State-wise PT and LWF, PF and ESIC ceilings and TDS projections are built in and kept current.', 'icon' => 'shield'],
                        ['title' => 'Your workflows', 'description' => 'Approval chains, custom fields and policies per company — no code, no consultants.', 'icon' => 'layers'],
                        ['title' => 'Private by design', 'description' => 'Every company is fully isolated; secrets are encrypted and every change is audited.', 'icon' => 'lock'],
                        ['title' => 'Reports in one click', 'description' => 'Live dashboards and a formatted Excel report for management every month.', 'icon' => 'bar-chart'],
                    ]],
                ['key' => 'how_it_works', 'title' => 'Live in three steps',
                    'steps' => [
                        ['title' => 'Create your workspace', 'description' => 'Sign up, add branches, departments and your logo.'],
                        ['title' => 'Bring your people', 'description' => 'Import employees, set policies and salary structures.'],
                        ['title' => 'Run HR on autopilot', 'description' => 'Attendance flows in, payroll runs, approvals happen on mobile.'],
                    ]],
                ['key' => 'testimonials', 'title' => 'What our customers say', 'subtitle' => 'Add real customer quotes in Settings → Landing page.', 'testimonials' => []],
                ['key' => 'plans', 'title' => 'Simple pricing in rupees', 'subtitle' => 'Start free, upgrade when your team grows. No setup fees.'],
                ['key' => 'faq', 'title' => 'Questions, answered', 'subtitle' => 'Anything else? Write to us below.',
                    'faqs' => [
                        ['question' => 'Is payroll compliant with Indian law?', 'answer' => 'Yes. PF, ESIC, professional tax and labour welfare fund follow state rules, and income tax is projected under both the old and new regimes with investment declarations.'],
                        ['question' => 'Can we connect our biometric machines?', 'answer' => 'Yes. Register a device, give its token to your vendor, and punches arrive automatically. Machines without push support can import a CSV.'],
                        ['question' => 'Is our employee data safe?', 'answer' => 'Each company has a completely separate workspace. Passwords and keys are encrypted, files are private and every change is recorded in the audit log.'],
                        ['question' => 'Do employees get a mobile app?', 'answer' => 'Yes. Employees clock in, apply for leave, see payslips and tax, submit claims and reviews from the app.'],
                        ['question' => 'How long does setup take?', 'answer' => 'Most companies are live the same day: create the workspace, import employees and set your policies.'],
                        ['question' => 'Can we change plans later?', 'answer' => 'Anytime. Upgrade or downgrade from the Plans page; billing adjusts automatically.'],
                    ]],
                ['key' => 'newsletter', 'title' => 'HR and compliance updates, monthly', 'subtitle' => 'Statutory changes, product news and practical HR tips. No spam.'],
                ['key' => 'contact', 'title' => 'Talk to us', 'subtitle' => 'Book a demo or ask anything — we usually reply within one working day.'],
                ['key' => 'footer', 'description' => 'Career Creed HRMS — the HR platform for growing Indian companies.',
                    'links' => ['product' => [['name' => 'Features', 'href' => '#features'], ['name' => 'Pricing', 'href' => '#pricing'], ['name' => 'FAQ', 'href' => '#faq']]],
                    'social_links' => []],
            ],
            'section_order' => ['header', 'hero', 'features', 'why_choose_us', 'how_it_works', 'testimonials', 'plans', 'faq', 'newsletter', 'contact', 'footer'],
            'section_visibility' => ['header' => true, 'hero' => true, 'features' => true, 'why_choose_us' => true, 'how_it_works' => true, 'testimonials' => false,
                'plans' => true, 'faq' => true, 'newsletter' => true, 'contact' => true, 'footer' => true],
            'seo' => [
                'meta_title' => 'Career Creed HRMS — HR, payroll and attendance software for India',
                'meta_description' => 'Attendance, leave, statutory payroll (PF, ESIC, PT, TDS), performance and assets in one HR platform for Indian companies.',
                'meta_keywords' => 'HRMS India, payroll software India, attendance software, leave management, PF ESIC payroll',
            ],
        ];
    }
}
