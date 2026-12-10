<?php

namespace App\Api;

use App\Models\PlanOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Subscriptions & GST billing for the SaaS (India).
 *
 *  - billing cycles: monthly, quarterly, yearly; enterprise plans are sold by the team (no checkout)
 *  - one activation path for every paid or approved order: sets the period (a renewal of the same plan
 *    extends the current period instead of restarting it), ends any trial, and raises a GST tax invoice
 *  - GST: CGST + SGST when the buyer is in the seller's state, IGST otherwise (or when the state is unknown)
 *  - invoice numbers: {prefix}/{FY}/{00001}, one series per financial year
 */
class Subscriptions
{
    public const CYCLES = ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12];

    /** Indian state / UT codes as used in GSTINs. */
    public const STATES = [
        '01' => 'Jammu & Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand',
        '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya',
        '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh',
        '24' => 'Gujarat', '26' => 'Dadra & Nagar Haveli and Daman & Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa',
        '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman & Nicobar Islands',
        '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh',
    ];

    public const GSTIN_REGEX = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    // ------------------------------------------------------------------ settings (super admin)

    public static function superAdminId(): ?int
    {
        return DB::table('users')->where('type', 'superadmin')->orderBy('id')->value('id');
    }

    /** Seller (platform) GST and billing settings with defaults. */
    public static function settings(): array
    {
        $s = DB::table('settings')->where('user_id', self::superAdminId() ?? 0)->where('key', 'like', 'billing_%')->pluck('value', 'key');

        return [
            'legal_name' => $s['billing_legal_name'] ?? config('app.name', 'Career Creed HRMS'),
            'gstin' => $s['billing_gstin'] ?? null,
            'pan' => $s['billing_pan'] ?? null,
            'address' => $s['billing_address'] ?? null,
            'state_code' => $s['billing_state_code'] ?? (isset($s['billing_gstin']) ? substr((string) $s['billing_gstin'], 0, 2) : null),
            'email' => $s['billing_email'] ?? null,
            'gst_rate' => isset($s['billing_gst_rate']) && $s['billing_gst_rate'] !== '' ? (float) $s['billing_gst_rate'] : 18.0,
            'sac' => $s['billing_sac'] ?? '998314',
            'prices_include_gst' => in_array($s['billing_prices_include_gst'] ?? '0', ['1', 'true', 'on'], true),
            'prefix' => $s['billing_invoice_prefix'] ?? 'CC',
            'grace_days' => isset($s['billing_grace_days']) && $s['billing_grace_days'] !== '' ? (int) $s['billing_grace_days'] : 7,
            'reminder_days' => array_values(array_filter(array_map('intval', explode(',', (string) ($s['billing_reminder_days'] ?? '7,3,1'))))),
        ];
    }

    // ------------------------------------------------------------------ pricing

    public static function priceFor(object $plan, string $cycle): float
    {
        return match ($cycle) {
            'yearly' => (float) ($plan->yearly_price ?: $plan->price * 12),
            'quarterly' => (float) ($plan->quarterly_price ?: $plan->price * 3),
            default => (float) $plan->price,
        };
    }

    /**
     * The coupon for `$code`, checked: active, not expired, within use limits and spend range.
     * Returns null for an empty code; throws a validation error for an unusable one.
     */
    public static function coupon(?string $code, int $companyId, float $amount): ?object
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }
        $c = DB::table('coupons')->whereRaw('upper(code) = upper(?)', [$code])->first();
        $fail = fn (string $m) => throw ValidationException::withMessages(['coupon_code' => $m]);
        if (! $c || ! in_array((string) $c->status, ['1', 'true', 'active', 'on'], true)) {
            $fail('This coupon code is not valid.');
        }
        if ($c->expiry_date && Carbon::parse($c->expiry_date)->endOfDay()->isPast()) {
            $fail('This coupon has expired.');
        }
        $used = DB::table('plan_orders')->where('coupon_id', $c->id)->where('status', 'approved');
        if ((int) $c->use_limit_per_coupon > 0 && (clone $used)->count() >= (int) $c->use_limit_per_coupon) {
            $fail('This coupon has been fully used.');
        }
        if ((int) $c->use_limit_per_user > 0 && (clone $used)->where('user_id', $companyId)->count() >= (int) $c->use_limit_per_user) {
            $fail('You have already used this coupon.');
        }
        if ((float) $c->minimum_spend > 0 && $amount < (float) $c->minimum_spend) {
            $fail('This coupon needs a minimum spend of ₹' . number_format((float) $c->minimum_spend) . '.');
        }
        if ((float) $c->maximum_spend > 0 && $amount > (float) $c->maximum_spend) {
            $fail('This coupon applies to orders up to ₹' . number_format((float) $c->maximum_spend) . '.');
        }

        return $c;
    }

    /** Price breakdown for a checkout: list price, coupon discount, final amount (what the gateway charges). */
    public static function quote(object $plan, string $cycle, ?string $couponCode, int $companyId): array
    {
        if (! isset(self::CYCLES[$cycle])) {
            throw ValidationException::withMessages(['billing_cycle' => 'Choose monthly, quarterly or yearly billing.']);
        }
        $original = round(self::priceFor($plan, $cycle), 2);
        $coupon = self::coupon($couponCode, $companyId, $original);
        $discount = 0.0;
        if ($coupon) {
            $discount = strtolower((string) $coupon->type) === 'percentage'
                ? round($original * (float) $coupon->discount_amount / 100, 2)
                : min((float) $coupon->discount_amount, $original);
        }
        $final = max(0, round($original - $discount, 2));
        $tax = self::gst($final, self::settings()['state_code'], null);

        return ['original' => $original, 'discount' => $discount, 'final' => $tax['total'], 'net' => $final, 'coupon_id' => $coupon?->id, 'gst' => $tax];
    }

    // ------------------------------------------------------------------ GST

    /**
     * Split an amount into taxable value and GST. Prices exclude GST unless the super admin set
     * "prices include GST". Intra-state (same state code) → CGST + SGST; otherwise IGST.
     */
    public static function gst(float $amount, ?string $sellerState, ?string $buyerState): array
    {
        $s = self::settings();
        $rate = $s['gst_rate'];
        if ($s['prices_include_gst']) {
            $taxable = round($amount * 100 / (100 + $rate), 2);
            $tax = round($amount - $taxable, 2);
        } else {
            $taxable = round($amount, 2);
            $tax = round($amount * $rate / 100, 2);
        }
        $intra = $sellerState && $buyerState && $sellerState === $buyerState;
        $half = round($tax / 2, 2);

        return [
            'rate' => $rate,
            'taxable' => $taxable,
            'cgst' => $intra ? $half : 0.0,
            'sgst' => $intra ? round($tax - $half, 2) : 0.0,
            'igst' => $intra ? 0.0 : $tax,
            'tax' => $tax,
            'total' => round($taxable + $tax, 2),
            'intra' => (bool) $intra,
        ];
    }

    /** Financial year label for a date, e.g. 2026-27. */
    public static function fy(Carbon $d): string
    {
        $start = $d->month >= 4 ? $d->year : $d->year - 1;

        return $start . '-' . substr((string) ($start + 1), -2);
    }

    // ------------------------------------------------------------------ activation

    /**
     * Activate a paid / approved order: subscription period, plan on the company (trial ended),
     * GST invoice and the invoice email. Safe to call twice for the same order.
     */
    public static function activate(PlanOrder $order): ?object
    {
        if ($order->invoice_id) {
            return DB::table('invoices')->find($order->invoice_id);
        }
        $plan = DB::table('plans')->find($order->plan_id);
        $company = DB::table('users')->find($order->user_id);
        if (! $plan || ! $company) {
            return null;
        }
        $cycle = isset(self::CYCLES[$order->billing_cycle]) ? $order->billing_cycle : 'monthly';
        $months = self::CYCLES[$cycle];

        // a renewal of the plan the company is on (still active) continues from the current expiry
        $currentEnd = $company->plan_expire_date ? Carbon::parse($company->plan_expire_date) : null;
        $start = ($currentEnd && (int) $company->plan_id === (int) $plan->id && $currentEnd->isFuture()) ? $currentEnd->copy() : now('Asia/Kolkata')->startOfDay();
        $end = Billing::isFree($plan) ? null : $start->copy()->addMonthsNoOverflow($months);

        DB::table('users')->where('id', $company->id)->update([
            'plan_id' => $plan->id, 'plan_is_active' => 1, 'plan_expire_date' => $end, 'is_trial' => 'off', 'trial_expire_date' => null, 'updated_at' => now(),
        ]);
        DB::table('plan_orders')->where('id', $order->id)->update(['period_start' => $start->toDateString(), 'period_end' => $end?->toDateString()]);

        $invoice = (float) $order->final_price > 0 ? self::invoice($order->fresh(), $plan, $start, $end) : null;
        if ($invoice) {
            self::mailInvoice($invoice);
        }

        return $invoice;
    }

    /** Raise the GST tax invoice for an order (numbered per financial year). */
    public static function invoice(PlanOrder $order, object $plan, Carbon $start, ?Carbon $end): object
    {
        return DB::transaction(function () use ($order, $plan, $start, $end) {
            $s = self::settings();
            $profile = DB::table('billing_profiles')->where('company_id', $order->user_id)->first();
            $company = DB::table('users')->find($order->user_id);
            $buyerState = $profile->state_code ?? ($profile && $profile->gstin ? substr($profile->gstin, 0, 2) : null);
            // the order total is what was charged: split it back into taxable value and GST
            $charged = (float) $order->final_price;
            $tax = self::gstFromTotal($charged, $s['state_code'], $buyerState);
            $date = now('Asia/Kolkata');   // Indian tax invoices carry the Indian date
            $fy = self::fy($date);
            // serialise numbering per financial year so two payments at once never share a number
            if (DB::getDriverName() === 'pgsql') {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['invoice-seq-' . $fy]);
                $seq = (int) DB::table('invoices')->where('fy', $fy)->max('sequence') + 1;
            } else {
                $seq = (int) (DB::table('invoices')->where('fy', $fy)->orderByDesc('sequence')->lockForUpdate()->value('sequence') ?? 0) + 1;
            }
            $number = sprintf('%s/%s/%05d', $s['prefix'], $fy, $seq);
            $id = DB::table('invoices')->insertGetId([
                'company_id' => $order->user_id, 'plan_order_id' => $order->id, 'number' => $number, 'fy' => $fy, 'sequence' => $seq,
                'invoice_date' => $date->toDateString(), 'period_start' => $start->toDateString(), 'period_end' => $end?->toDateString(),
                'plan_name' => $plan->name, 'billing_cycle' => $order->billing_cycle,
                'seller' => json_encode(['name' => $s['legal_name'], 'gstin' => $s['gstin'], 'pan' => $s['pan'], 'address' => $s['address'], 'state_code' => $s['state_code'], 'email' => $s['email']]),
                'buyer' => json_encode(['name' => $profile->legal_name ?? $company->name, 'gstin' => $profile->gstin ?? null, 'address' => trim(implode(', ', array_filter([$profile->address ?? null, $profile->city ?? null, $profile->pincode ?? null]))),
                    'state_code' => $buyerState, 'email' => $profile->billing_email ?? $company->email]),
                'place_of_supply' => $buyerState ?? $s['state_code'], 'sac' => $s['sac'], 'gst_rate' => $tax['rate'], 'discount' => (float) $order->discount_amount,
                'taxable_value' => $tax['taxable'], 'cgst' => $tax['cgst'], 'sgst' => $tax['sgst'], 'igst' => $tax['igst'], 'total' => $tax['total'],
                'payment_method' => $order->payment_method, 'payment_reference' => $order->payment_id, 'status' => 'paid', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('plan_orders')->where('id', $order->id)->update(['invoice_id' => $id]);

            return DB::table('invoices')->find($id);
        });
    }

    /** GST split of an amount that already includes the tax (used for charged order totals). */
    public static function gstFromTotal(float $total, ?string $sellerState, ?string $buyerState): array
    {
        $rate = self::settings()['gst_rate'];
        $taxable = round($total * 100 / (100 + $rate), 2);
        $tax = round($total - $taxable, 2);
        $intra = $sellerState && $buyerState && $sellerState === $buyerState;
        $half = round($tax / 2, 2);

        return ['rate' => $rate, 'taxable' => $taxable, 'cgst' => $intra ? $half : 0.0, 'sgst' => $intra ? round($tax - $half, 2) : 0.0, 'igst' => $intra ? 0.0 : $tax, 'total' => round($total, 2)];
    }

    public static function mailInvoice(object $invoice): void
    {
        $buyer = json_decode((string) $invoice->buyer, true) ?: [];
        if (empty($buyer['email'])) {
            return;
        }
        try {
            $pdf = self::pdf($invoice);
            Mail::raw("Thank you for your payment.\n\nInvoice {$invoice->number} for {$invoice->plan_name} ({$invoice->billing_cycle}) is attached.\nTotal: ₹" . number_format((float) $invoice->total, 2) . "\n\n" . config('app.name'),
                function ($m) use ($buyer, $invoice, $pdf) {
                    $m->to($buyer['email'])->subject("Invoice {$invoice->number}")->attachData($pdf, str_replace('/', '-', $invoice->number) . '.pdf', ['mime' => 'application/pdf']);
                });
        } catch (\Throwable $e) {
            Log::warning('Invoice email failed', ['invoice' => $invoice->number, 'error' => $e->getMessage()]);
        }
    }

    /** PDF bytes of a GST tax invoice. */
    public static function pdf(object $invoice): string
    {
        $seller = json_decode((string) $invoice->seller, true) ?: [];
        $buyer = json_decode((string) $invoice->buyer, true) ?: [];
        $logo = null;
        if ($owner = self::superAdminId()) {
            $path = DB::table('settings')->where('user_id', $owner)->where('key', 'logoLight')->value('value');
            if ($path && \Illuminate\Support\Facades\Storage::disk('public')->exists($path)) {
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? null;
                $logo = $mime ? 'data:' . $mime . ';base64,' . base64_encode(\Illuminate\Support\Facades\Storage::disk('public')->get($path)) : null;
            }
        }

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('invoices.gst', [
            'invoice' => $invoice, 'seller' => $seller, 'buyer' => $buyer, 'logo' => $logo,
            'stateName' => fn (?string $c) => $c ? (self::STATES[$c] ?? $c) . " ({$c})" : '—',
            'words' => self::amountInWords((float) $invoice->total),
        ])->setPaper('a4')->output();
    }

    /** "Rupees Eleven Thousand Eight Hundred and Five Only" style amount in words (Indian system). */
    public static function amountInWords(float $amount): string
    {
        $rupees = (int) floor($amount);
        $paise = (int) round(($amount - $rupees) * 100);
        $words = self::indianWords($rupees) ?: 'Zero';
        $out = "Rupees {$words}";
        if ($paise > 0) {
            $out .= ' and ' . self::indianWords($paise) . ' Paise';
        }

        return $out . ' Only';
    }

    private static function indianWords(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $two = fn (int $x) => $x < 20 ? $ones[$x] : trim($tens[intdiv($x, 10)] . ' ' . $ones[$x % 10]);
        $three = fn (int $x) => trim(($x >= 100 ? $ones[intdiv($x, 100)] . ' Hundred' . ($x % 100 ? ' ' : '') : '') . ($x % 100 ? $two($x % 100) : ''));
        $parts = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand']] as [$div, $name]) {
            if ($n >= $div) {
                $parts[] = self::indianWords(intdiv($n, $div)) . ' ' . $name;
                $n %= $div;
            }
        }
        if ($n > 0) {
            $parts[] = $three($n);
        }

        return trim(implode(' ', $parts));
    }

    // ------------------------------------------------------------------ licences & usage

    /** Plan, limits and usage of a company (for the Plans page, renewals and downgrade checks). */
    public static function usage(int $companyId): array
    {
        $c = DB::table('users')->find($companyId);
        $plan = $c && $c->plan_id ? DB::table('plans')->find($c->plan_id) : null;
        $companyUsers = DB::table('users')->where('id', $companyId)->orWhere('created_by', $companyId)->pluck('id');
        $employees = DB::table('employees')->whereIn('created_by', $companyUsers)->count();
        $users = Billing::seatCount($companyId);
        $storageMb = round((float) DB::table('media')->whereIn('created_by', $companyUsers)->sum('size') / 1048576, 1);
        $onTrial = $c && in_array($c->is_trial, ['on', '1', 1, true], true);
        $endsAt = $onTrial ? $c->trial_expire_date : ($c->plan_expire_date ?? null);

        return [
            'plan' => $plan ? ['id' => (int) $plan->id, 'name' => $plan->name, 'modules' => $plan->modules ? json_decode($plan->modules, true) : null] : null,
            'trial' => $onTrial,
            'expiresAt' => $endsAt ? Carbon::parse($endsAt)->toDateString() : null,
            'daysLeft' => $endsAt ? (int) now()->startOfDay()->diffInDays(Carbon::parse($endsAt)->startOfDay(), false) : null,
            'expired' => Billing::expired($c),
            'limits' => [
                'employees' => ['used' => $employees, 'limit' => (int) ($plan->max_employees ?? 0)],
                'users' => ['used' => $users, 'limit' => (int) ($plan->max_users ?? 0)],
                'storage' => ['used' => $storageMb, 'limit' => (float) ($plan->storage_limit ?? 0) * 1024, 'unit' => 'MB'],
            ],
            'lastOrder' => DB::table('plan_orders')->where('user_id', $companyId)->where('status', 'approved')->orderByDesc('id')->first(['plan_id', 'billing_cycle']),
        ];
    }

    /** Refuse a downgrade that would leave the company above the new plan's employee / user limits. */
    public static function assertFits(int $companyId, object $plan): void
    {
        $u = self::usage($companyId);
        foreach (['employees' => 'max_employees', 'users' => 'max_users'] as $what => $col) {
            $limit = (int) ($plan->$col ?? 0);
            $used = $u['limits'][$what]['used'];
            if ($limit > 0 && $used > $limit) {
                throw ValidationException::withMessages(['plan_id' => "The {$plan->name} plan allows {$limit} {$what}, but you have {$used}. Remove " . ($used - $limit) . " {$what} or choose a bigger plan."]);
            }
        }
    }
}
