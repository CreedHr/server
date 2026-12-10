<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\Subscriptions;
use App\Http\Controllers\Controller;
use App\Models\PaymentSetting;
use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Razorpay\Api\Api as RazorpayApi;
use Stripe\PaymentIntent;
use Stripe\Stripe;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Plan checkout, invoices and licence usage over the JSON API.
 *
 *   GET  /billing/gateways                gateways the company can pay with
 *   POST /billing/quote                   { plan_id, billing_cycle, coupon_code } → price, discount, GST, total
 *   POST /billing/checkout                bank / manual / free orders complete here; Stripe, Razorpay, Cashfree return what their JS checkout needs
 *   POST /billing/{stripe|razorpay|cashfree}/confirm   server-side payment verification → plan activated + GST invoice
 *   POST /billing/contact-sales           enterprise plans: creates a plan request for the super admin
 *   GET  /billing/orders | /billing/invoices | /billing/invoices/{id}/pdf | /billing/usage
 *   GET|PUT /billing/profile              the company's GST details printed on invoices
 *
 * All amounts are in rupees; prices are exclusive of GST unless the super admin set "prices include GST".
 */
class BillingController extends Controller
{
    private const CYCLE_RULE = 'required|in:monthly,quarterly,yearly';

    private function settings(): array
    {
        return PaymentSetting::getUserSettings(Subscriptions::superAdminId());
    }

    private function companyId(Request $request): int
    {
        $ctx = new ApiContext($request->user());

        return (int) ($ctx->companyId ?? $ctx->user->id);
    }

    private function assertBuyer(Request $request): void
    {
        if (! in_array($request->user()->type, ['company', 'superadmin'], true)) {
            throw new HttpException(403, 'Only the company administrator can manage the subscription.');
        }
    }

    private function sellablePlan(int $planId): Plan
    {
        $plan = Plan::where('is_plan_enable', 'on')->find($planId);
        if (! $plan) {
            throw ValidationException::withMessages(['plan_id' => 'This plan is not available.']);
        }
        if ($plan->is_enterprise) {
            throw ValidationException::withMessages(['plan_id' => "{$plan->name} is an enterprise plan — use “Contact sales” and our team will set it up for you."]);
        }

        return $plan;
    }

    /** Gateways switched on by the super admin (manual / offline is stored as is_manually_enabled). */
    private function enabledGateways(): array
    {
        $enabled = getEnabledPaymentMethods();
        if (in_array($this->settings()['is_manually_enabled'] ?? null, ['1', 1, true, 'true', 'on'], true)) {
            $enabled['manual'] = [];
        }

        return $enabled;
    }

    /** GET /billing/gateways */
    public function gateways(): JsonResponse
    {
        $enabled = $this->enabledGateways();
        $labels = ['stripe' => 'Card (Stripe)', 'razorpay' => 'Razorpay — UPI, cards, net banking', 'cashfree' => 'Cashfree — UPI, cards, net banking',
            'bank' => 'Bank transfer (NEFT / RTGS)', 'manual' => 'Manual / offline payment', 'paypal' => 'PayPal'];
        $apiReady = ['stripe', 'razorpay', 'cashfree', 'bank', 'manual'];
        $methods = [];
        foreach ($enabled as $id => $config) {
            $methods[] = ['id' => $id, 'label' => $labels[$id] ?? ucfirst($id), 'checkout' => in_array($id, $apiReady, true) ? 'api' : 'unsupported'];
        }
        $s = Subscriptions::settings();

        return response()->json(['currency' => 'INR', 'methods' => $methods, 'gstRate' => $s['gst_rate'], 'pricesIncludeGst' => $s['prices_include_gst']]);
    }

    /** POST /billing/quote */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate(['plan_id' => 'required|integer', 'billing_cycle' => self::CYCLE_RULE, 'coupon_code' => 'nullable|string|max:100']);
        $plan = $this->sellablePlan((int) $data['plan_id']);
        $q = Subscriptions::quote($plan, $data['billing_cycle'], $data['coupon_code'] ?? null, $this->companyId($request));

        return response()->json(['plan' => $plan->name, 'cycle' => $data['billing_cycle'], 'original' => $q['original'], 'discount' => $q['discount'],
            'taxable' => $q['gst']['taxable'], 'gst' => $q['gst']['tax'], 'gstRate' => $q['gst']['rate'], 'total' => $q['final']]);
    }

    /** POST /billing/checkout */
    public function checkout(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => 'required|integer',
            'billing_cycle' => self::CYCLE_RULE,
            'coupon_code' => 'nullable|string|max:100',
            'gateway' => 'required|string|max:50',
        ]);
        $this->assertBuyer($request);
        $companyId = $this->companyId($request);
        $plan = $this->sellablePlan((int) $data['plan_id']);
        Subscriptions::assertFits($companyId, $plan);
        if (! isset($this->enabledGateways()[$data['gateway']])) {
            throw ValidationException::withMessages(['gateway' => 'That payment method is not enabled.']);
        }
        $quote = Subscriptions::quote($plan, $data['billing_cycle'], $data['coupon_code'] ?? null, $companyId);
        $base = ['user_id' => $companyId, 'plan_id' => $plan->id, 'billing_cycle' => $data['billing_cycle'],
            'coupon_code' => $data['coupon_code'] ?? null, 'payment_method' => $data['gateway']];

        if ($quote['final'] <= 0) {
            $order = processPaymentSuccess($base + ['payment_id' => 'free-' . Str::lower(Str::random(10))]);

            return response()->json(['status' => 'approved', 'message' => "{$plan->name} activated.", 'order' => $this->order($order)], 201);
        }

        if (in_array($data['gateway'], ['bank', 'manual'], true)) {
            $order = createPlanOrder($base + ['payment_id' => null, 'status' => 'pending']);
            $bank = collect($this->settings())->filter(fn ($v, $k) => str_starts_with($k, 'bank_') && ! str_contains($k, 'secret'))->all();

            return response()->json([
                'status' => 'pending',
                'message' => 'Order created. Pay ₹' . number_format($quote['final'], 2) . ' and the administrator will activate the plan when the payment is received.',
                'order' => $this->order($order),
                'instructions' => $data['gateway'] === 'bank' ? $bank : [],
            ], 201);
        }

        $amountPaise = (int) round($quote['final'] * 100);
        $settings = $this->settings();

        if ($data['gateway'] === 'stripe') {
            if (empty($settings['stripe_secret'])) {
                throw ValidationException::withMessages(['gateway' => 'Stripe is not configured.']);
            }
            Stripe::setApiKey($settings['stripe_secret']);
            $intent = PaymentIntent::create([
                'amount' => $amountPaise, 'currency' => 'inr',
                'metadata' => ['plan_id' => $plan->id, 'billing_cycle' => $data['billing_cycle'], 'user_id' => $companyId],
                'description' => "Subscription to {$plan->name} ({$data['billing_cycle']})",
                'automatic_payment_methods' => ['enabled' => true],
            ]);
            $order = createPlanOrder($base + ['payment_id' => $intent->id, 'status' => 'pending']);

            return response()->json(['status' => 'requires_confirmation', 'clientSecret' => $intent->client_secret, 'publishableKey' => $settings['stripe_key'] ?? null, 'order' => $this->order($order)], 201);
        }

        if ($data['gateway'] === 'razorpay') {
            if (empty($settings['razorpay_key']) || empty($settings['razorpay_secret'])) {
                throw ValidationException::withMessages(['gateway' => 'Razorpay is not configured.']);
            }
            $rzp = (new RazorpayApi($settings['razorpay_key'], $settings['razorpay_secret']))->order->create([
                'receipt' => 'plan-' . $plan->id . '-' . time(), 'amount' => $amountPaise, 'currency' => 'INR',
                'notes' => ['plan_id' => (string) $plan->id, 'billing_cycle' => $data['billing_cycle'], 'company_id' => (string) $companyId],
            ]);
            $order = createPlanOrder($base + ['payment_id' => $rzp['id'], 'status' => 'pending']);

            return response()->json(['status' => 'requires_confirmation', 'razorpayOrderId' => $rzp['id'], 'razorpayKey' => $settings['razorpay_key'],
                'amount' => (int) $rzp['amount'], 'currency' => 'INR', 'order' => $this->order($order)], 201);
        }

        if ($data['gateway'] === 'cashfree') {
            [$base_url, $headers] = $this->cashfree();
            $company = User::find($companyId);
            $profile = DB::table('billing_profiles')->where('company_id', $companyId)->first();
            $orderId = 'CC' . $companyId . '-' . now()->format('ymdHis') . '-' . Str::upper(Str::random(4));
            $res = Http::withHeaders($headers)->timeout(20)->post($base_url . '/orders', [
                'order_id' => $orderId, 'order_amount' => round($quote['final'], 2), 'order_currency' => 'INR',
                'customer_details' => ['customer_id' => 'company-' . $companyId, 'customer_email' => $profile->billing_email ?? $company->email,
                    'customer_phone' => preg_replace('/\D/', '', (string) ($profile->phone ?? '')) ?: '9999999999', 'customer_name' => $profile->legal_name ?? $company->name],
                'order_note' => "{$plan->name} ({$data['billing_cycle']})",
                'order_meta' => ['return_url' => rtrim((string) (env('FRONTEND_URL') ?: config('app.url')), '/') . '/plans?cashfree_order={order_id}'],
            ]);
            if (! $res->successful()) {
                throw ValidationException::withMessages(['gateway' => 'Cashfree refused the order: ' . Str::limit((string) ($res->json('message') ?? $res->body()), 200)]);
            }
            $order = createPlanOrder($base + ['payment_id' => $orderId, 'status' => 'pending']);

            return response()->json(['status' => 'requires_confirmation', 'cashfreeOrderId' => $orderId, 'paymentSessionId' => $res->json('payment_session_id'),
                'mode' => $this->cashfreeMode(), 'order' => $this->order($order)], 201);
        }

        throw ValidationException::withMessages(['gateway' => 'This gateway only offers a hosted redirect checkout. Use Razorpay, Cashfree, Stripe, bank transfer or manual payment.']);
    }

    private function cashfreeMode(): string
    {
        return strtolower((string) ($this->settings()['cashfree_mode'] ?? 'sandbox')) === 'production' ? 'production' : 'sandbox';
    }

    /** [base url, headers] for the Cashfree PG API (keys: Platform → Payment gateways → Cashfree). */
    private function cashfree(): array
    {
        $s = $this->settings();
        if (empty($s['cashfree_public_key']) || empty($s['cashfree_secret_key'])) {
            throw ValidationException::withMessages(['gateway' => 'Cashfree is not configured.']);
        }
        $base = $this->cashfreeMode() === 'production' ? 'https://api.cashfree.com/pg' : 'https://sandbox.cashfree.com/pg';

        return [$base, ['x-client-id' => $s['cashfree_public_key'], 'x-client-secret' => $s['cashfree_secret_key'], 'x-api-version' => '2023-08-01', 'Accept' => 'application/json']];
    }

    /** The pending order of this company that a gateway payment belongs to. */
    private function pendingOrder(int $companyId, string $paymentId): PlanOrder
    {
        $order = PlanOrder::where('user_id', $companyId)->where('payment_id', $paymentId)->first();
        if (! $order) {
            throw ValidationException::withMessages(['payment' => 'No order was started for this payment.']);
        }

        return $order;
    }

    private function complete(PlanOrder $order, string $paymentId): JsonResponse
    {
        if ($order->status !== 'approved') {
            $order = processPaymentSuccess(['user_id' => $order->user_id, 'plan_id' => $order->plan_id, 'billing_cycle' => $order->billing_cycle,
                'payment_method' => $order->payment_method, 'coupon_code' => $order->coupon_code, 'payment_id' => $paymentId]);
        }

        return response()->json(['status' => 'approved', 'order' => $this->order($order->fresh())]);
    }

    /** POST /billing/stripe/confirm */
    public function stripeConfirm(Request $request): JsonResponse
    {
        $data = $request->validate(['payment_intent_id' => 'required|string']);
        $companyId = $this->companyId($request);
        $order = $this->pendingOrder($companyId, $data['payment_intent_id']);
        $settings = $this->settings();
        if (empty($settings['stripe_secret'])) {
            throw ValidationException::withMessages(['gateway' => 'Stripe is not configured.']);
        }
        Stripe::setApiKey($settings['stripe_secret']);
        $intent = PaymentIntent::retrieve($data['payment_intent_id']);
        if ($intent->status !== 'succeeded' || (int) $intent->amount !== (int) round((float) $order->final_price * 100)) {
            throw ValidationException::withMessages(['payment_intent_id' => "Payment is {$intent->status}, not completed."]);
        }

        return $this->complete($order, $intent->id);
    }

    /** POST /billing/razorpay/confirm — checks Razorpay's signature on order_id|payment_id. */
    public function razorpayConfirm(Request $request): JsonResponse
    {
        $data = $request->validate(['razorpay_order_id' => 'required|string', 'razorpay_payment_id' => 'required|string', 'razorpay_signature' => 'required|string']);
        $order = $this->pendingOrder($this->companyId($request), $data['razorpay_order_id']);
        $secret = $this->settings()['razorpay_secret'] ?? null;
        if (! $secret) {
            throw ValidationException::withMessages(['gateway' => 'Razorpay is not configured.']);
        }
        $expected = hash_hmac('sha256', $data['razorpay_order_id'] . '|' . $data['razorpay_payment_id'], $secret);
        if (! hash_equals($expected, $data['razorpay_signature'])) {
            throw ValidationException::withMessages(['razorpay_signature' => 'Payment signature verification failed.']);
        }
        DB::table('plan_orders')->where('id', $order->id)->update(['notes' => 'Razorpay payment ' . $data['razorpay_payment_id']]);

        return $this->complete($order, $data['razorpay_order_id']);
    }

    /** POST /billing/cashfree/confirm — asks Cashfree for the order status (never trusts the browser). */
    public function cashfreeConfirm(Request $request): JsonResponse
    {
        $data = $request->validate(['order_id' => 'required|string|max:60']);
        $order = $this->pendingOrder($this->companyId($request), $data['order_id']);
        [$base, $headers] = $this->cashfree();
        $res = Http::withHeaders($headers)->timeout(20)->get($base . '/orders/' . urlencode($data['order_id']));
        $status = $res->json('order_status');
        if (! $res->successful() || $status !== 'PAID' || abs((float) $res->json('order_amount') - (float) $order->final_price) > 0.01) {
            throw ValidationException::withMessages(['order_id' => 'Payment is ' . strtolower((string) ($status ?? 'not found')) . ', not completed.']);
        }

        return $this->complete($order, $data['order_id']);
    }

    /** POST /billing/contact-sales — enterprise plan enquiry, lands in Plan Requests for the super admin. */
    public function contactSales(Request $request): JsonResponse
    {
        $data = $request->validate(['plan_id' => 'required|integer', 'message' => 'nullable|string|max:2000']);
        $this->assertBuyer($request);
        $companyId = $this->companyId($request);
        $plan = Plan::where('is_plan_enable', 'on')->find($data['plan_id']);
        if (! $plan) {
            throw ValidationException::withMessages(['plan_id' => 'This plan is not available.']);
        }
        if (DB::table('plan_requests')->where('user_id', $companyId)->where('plan_id', $plan->id)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['plan_id' => 'You already asked about this plan — our team will be in touch.']);
        }
        DB::table('plan_requests')->insert(['user_id' => $companyId, 'plan_id' => $plan->id, 'status' => 'pending',
            'message' => $data['message'] ?? 'Enterprise plan enquiry', 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => "Thanks — our team will contact you about the {$plan->name} plan."], 201);
    }

    /** GET /billing/orders — the caller's own orders. */
    public function orders(Request $request): JsonResponse
    {
        $orders = PlanOrder::where('user_id', $this->companyId($request))->orderByDesc('id')->limit(100)->get()->map(fn ($o) => $this->order($o));

        return response()->json(['orders' => $orders]);
    }

    /** GET /billing/invoices — the company's GST invoices. */
    public function invoices(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if ($ctx->isEmployee()) {
            throw new HttpException(403, 'Invoices are for the company administrator.');
        }
        $rows = DB::table('invoices')->where('company_id', $this->companyId($request))->orderByDesc('id')->limit(200)
            ->get(['id', 'number', 'invoice_date', 'plan_name', 'billing_cycle', 'period_start', 'period_end', 'taxable_value', 'cgst', 'sgst', 'igst', 'total', 'status']);

        return response()->json(['invoices' => $rows]);
    }

    /** GET /billing/invoices/{id}/pdf — the company's own invoice, or any invoice for the super admin. */
    public function invoicePdf(Request $request, int $id)
    {
        $ctx = new ApiContext($request->user());
        $invoice = DB::table('invoices')->find($id);
        if (! $invoice || (! $ctx->isSuperAdmin() && ((int) $invoice->company_id !== $this->companyId($request) || $ctx->isEmployee()))) {
            throw new HttpException(404, 'Invoice not found.');
        }

        return response(Subscriptions::pdf($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . str_replace('/', '-', $invoice->number) . '.pdf"',
        ]);
    }

    /** GET /billing/usage — plan, licence limits and usage, days left. */
    public function usage(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Usage belongs to a company account.');
        }

        return response()->json(Subscriptions::usage($this->companyId($request)));
    }

    /** GET /billing/profile */
    public function profile(Request $request): JsonResponse
    {
        $this->assertBuyer($request);
        $p = DB::table('billing_profiles')->where('company_id', $this->companyId($request))->first();

        return response()->json(['profile' => $p, 'states' => collect(Subscriptions::STATES)->map(fn ($n, $c) => ['code' => $c, 'name' => $n])->values()]);
    }

    /** PUT /billing/profile — GST details printed on invoices (GSTIN checked; its state wins). */
    public function saveProfile(Request $request): JsonResponse
    {
        $this->assertBuyer($request);
        // GSTIN / PAN are case-insensitive on paper: normalise before checking the format
        $request->merge(array_map(fn ($v) => is_string($v) ? strtoupper(trim($v)) : $v, $request->only(['gstin', 'pan'])));
        $data = $request->validate([
            'legal_name' => 'required|string|max:255',
            'gstin' => ['nullable', 'string', 'size:15', 'regex:' . Subscriptions::GSTIN_REGEX],
            'pan' => ['nullable', 'string', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/'],
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'state_code' => ['nullable', 'string', 'in:' . implode(',', array_keys(Subscriptions::STATES))],
            'pincode' => ['nullable', 'regex:/^[1-9][0-9]{5}$/'],
            'billing_email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:20',
        ], ['gstin.regex' => 'Enter a valid 15-character GSTIN, e.g. 29ABCDE1234F1Z5.', 'pan.regex' => 'Enter a valid PAN, e.g. ABCDE1234F.', 'pincode.regex' => 'Enter a 6-digit PIN code.']);
        foreach (['gstin', 'pan'] as $k) {
            if (! empty($data[$k])) {
                $data[$k] = strtoupper($data[$k]);
            }
        }
        if (! empty($data['gstin'])) {
            if (! isset(Subscriptions::STATES[substr($data['gstin'], 0, 2)])) {
                throw ValidationException::withMessages(['gstin' => 'The first two digits of the GSTIN are not an Indian state code.']);
            }
            $data['state_code'] = substr($data['gstin'], 0, 2);
            $data['pan'] = $data['pan'] ?? substr($data['gstin'], 2, 10);
        }
        $companyId = $this->companyId($request);
        DB::table('billing_profiles')->updateOrInsert(['company_id' => $companyId], $data + ['updated_at' => now(), 'created_at' => now()]);
        AuditLog::record('update', 'billing', $companyId, 'Billing (GST) details updated', [], $request->user(), $companyId);

        return response()->json(['message' => 'Billing details saved', 'profile' => DB::table('billing_profiles')->where('company_id', $companyId)->first()]);
    }

    private function order(PlanOrder $order): array
    {
        return [
            'id' => $order->id,
            'number' => $order->order_number,
            'plan' => $order->plan?->name ?? DB::table('plans')->where('id', $order->plan_id)->value('name'),
            'billingCycle' => $order->billing_cycle,
            'gateway' => $order->payment_method,
            'original' => (float) $order->original_price,
            'discount' => (float) $order->discount_amount,
            'total' => (float) $order->final_price,
            'status' => $order->status,
            'orderedAt' => $order->ordered_at,
            'periodEnd' => $order->period_end ?? null,
            'invoiceId' => $order->invoice_id ?? null,
        ];
    }
}
