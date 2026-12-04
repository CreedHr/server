<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use App\Models\PaymentSetting;
use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Razorpay\Api\Api as RazorpayApi;
use Stripe\PaymentIntent;
use Stripe\Stripe;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Plan checkout over the JSON API (the old web checkout used Inertia redirects).
 *
 * Bank/manual/free orders are created immediately; Stripe and Razorpay return the data a
 * JS checkout needs and are confirmed through the endpoints below. Gateways that only work
 * through a hosted redirect page are reported as unavailable rather than silently failing.
 */
class BillingController extends Controller
{
    /** GET /billing/gateways */
    public function gateways(): JsonResponse
    {
        $enabled = getEnabledPaymentMethods();
        $labels = [
            'stripe' => 'Card (Stripe)', 'paypal' => 'PayPal', 'razorpay' => 'Razorpay',
            'bank' => 'Bank transfer', 'manual' => 'Manual / offline payment',
            'mercadopago' => 'Mercado Pago', 'paystack' => 'Paystack', 'flutterwave' => 'Flutterwave',
            'paytabs' => 'PayTabs', 'skrill' => 'Skrill', 'coingate' => 'CoinGate', 'payfast' => 'PayFast',
            'tap' => 'Tap Payments', 'xendit' => 'Xendit', 'paytr' => 'PayTR', 'mollie' => 'Mollie',
            'toyyibpay' => 'ToyyibPay', 'cashfree' => 'Cashfree', 'iyzipay' => 'iyzico',
            'benefit' => 'Benefit', 'ozow' => 'Ozow', 'easebuzz' => 'Easebuzz', 'khalti' => 'Khalti',
            'authorizenet' => 'Authorize.Net', 'fedapay' => 'FedaPay', 'payhere' => 'PayHere',
            'cinetpay' => 'CinetPay', 'paymentwall' => 'Paymentwall',
        ];

        $apiReady = ['stripe', 'razorpay', 'bank', 'manual'];
        $methods = [];
        foreach ($enabled as $id => $config) {
            $methods[] = [
                'id' => $id,
                'label' => $labels[$id] ?? ucfirst($id),
                'checkout' => in_array($id, $apiReady, true) ? 'api' : 'unsupported',
            ];
        }

        $superAdminId = User::where('type', 'superadmin')->first()?->id;
        $currency = $superAdminId ? (Setting::getUserSettings($superAdminId)['defaultCurrency'] ?? 'usd') : 'usd';

        return response()->json(['currency' => $currency, 'methods' => $methods]);
    }

    /** POST /billing/checkout */
    public function checkout(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => 'required|exists:plans,id',
            'billing_cycle' => 'required|in:monthly,yearly',
            'coupon_code' => 'nullable|string|max:100',
            'gateway' => 'required|string|max:50',
        ]);
        $ctx = new ApiContext($request->user());
        if (! in_array($request->user()->type, ['company', 'superadmin'], true)) {
            throw new HttpException(403, 'Only a company administrator can buy a plan.');
        }

        $plan = Plan::where('is_plan_enable', 'on')->find($data['plan_id']);
        if (! $plan) {
            throw ValidationException::withMessages(['plan_id' => 'This plan is not available.']);
        }

        if (! isset(getEnabledPaymentMethods()[$data['gateway']]) && ! in_array($data['gateway'], ['bank', 'manual'], true)) {
            throw ValidationException::withMessages(['gateway' => 'That payment method is not enabled.']);
        }

        $pricing = calculatePlanPricing($plan, $data['coupon_code'] ?? null, $data['billing_cycle']);
        $base = [
            'user_id' => $ctx->companyId ?? $ctx->user->id,
            'plan_id' => $plan->id,
            'billing_cycle' => $data['billing_cycle'],
            'coupon_code' => $data['coupon_code'] ?? null,
            'payment_method' => $data['gateway'],
        ];

        if ((float) $pricing['final_price'] <= 0) {
            $order = processPaymentSuccess($base + ['payment_id' => 'free-' . Str::lower(Str::random(10))]);

            return response()->json([
                'status' => 'approved',
                'message' => "{$plan->name} activated.",
                'order' => $this->order($order),
            ], 201);
        }

        if (in_array($data['gateway'], ['bank', 'manual'], true)) {
            $order = createPlanOrder($base + ['payment_id' => null, 'status' => 'pending']);
            $superAdminId = User::where('type', 'superadmin')->first()?->id;
            $settings = $superAdminId ? PaymentSetting::getUserSettings($superAdminId) : [];
            $bank = collect($settings)->filter(fn ($v, $k) => str_starts_with($k, 'bank_') && ! str_contains($k, 'secret'))->all();

            return response()->json([
                'status' => 'pending',
                'message' => 'Order created. Upload the payment proof or wait for the administrator to approve it.',
                'order' => $this->order($order),
                'instructions' => $data['gateway'] === 'bank' ? $bank : [],
            ], 201);
        }

        if ($data['gateway'] === 'stripe') {
            $settings = PaymentSetting::getUserSettings(User::where('type', 'superadmin')->first()?->id);
            $secret = $settings['stripe_secret'] ?? null;
            if (! $secret) {
                throw ValidationException::withMessages(['gateway' => 'Stripe is not configured.']);
            }
            Stripe::setApiKey($secret);
            $currency = Setting::getUserSettings(User::where('type', 'superadmin')->first()?->id)['defaultCurrency'] ?? 'usd';
            $intent = PaymentIntent::create([
                'amount' => (int) round(((float) $pricing['final_price']) * 100),
                'currency' => strtolower($currency),
                'metadata' => ['plan_id' => $plan->id, 'billing_cycle' => $data['billing_cycle'], 'user_id' => $base['user_id']],
                'description' => "Subscription to {$plan->name} ({$data['billing_cycle']})",
                'automatic_payment_methods' => ['enabled' => true],
            ]);
            $order = createPlanOrder($base + ['payment_id' => $intent->id, 'status' => 'pending']);

            return response()->json([
                'status' => 'requires_confirmation',
                'clientSecret' => $intent->client_secret,
                'publishableKey' => $settings['stripe_key'] ?? null,
                'order' => $this->order($order),
            ], 201);
        }

        if ($data['gateway'] === 'razorpay') {
            $settings = PaymentSetting::getUserSettings(User::where('type', 'superadmin')->first()?->id);
            $key = $settings['razorpay_key'] ?? null;
            $secret = $settings['razorpay_secret'] ?? null;
            if (! $key || ! $secret) {
                throw ValidationException::withMessages(['gateway' => 'Razorpay is not configured.']);
            }
            $api = new RazorpayApi($key, $secret);
            $currency = Setting::getUserSettings(User::where('type', 'superadmin')->first()?->id)['defaultCurrency'] ?? 'INR';
            $rzp = $api->order->create([
                'receipt' => 'plan-' . $plan->id . '-' . time(),
                'amount' => (int) round(((float) $pricing['final_price']) * 100),
                'currency' => strtoupper($currency),
                'notes' => ['plan_id' => (string) $plan->id, 'billing_cycle' => $data['billing_cycle']],
            ]);
            $order = createPlanOrder($base + ['payment_id' => $rzp['id'], 'status' => 'pending']);

            return response()->json([
                'status' => 'requires_confirmation',
                'razorpayOrderId' => $rzp['id'],
                'razorpayKey' => $key,
                'amount' => (int) $rzp['amount'],
                'currency' => $rzp['currency'],
                'order' => $this->order($order),
            ], 201);
        }

        throw ValidationException::withMessages([
            'gateway' => 'This gateway uses a hosted redirect checkout. Enable Stripe, Razorpay, bank transfer or manual payment, or pay through the provider directly.',
        ]);
    }

    /** POST /billing/stripe/confirm */
    public function stripeConfirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'payment_intent_id' => 'required|string',
            'plan_id' => 'required|exists:plans,id',
            'billing_cycle' => 'required|in:monthly,yearly',
            'coupon_code' => 'nullable|string',
        ]);
        $ctx = new ApiContext($request->user());
        $settings = PaymentSetting::getUserSettings(User::where('type', 'superadmin')->first()?->id);
        if (empty($settings['stripe_secret'])) {
            throw ValidationException::withMessages(['gateway' => 'Stripe is not configured.']);
        }
        Stripe::setApiKey($settings['stripe_secret']);
        $intent = PaymentIntent::retrieve($data['payment_intent_id']);
        if ($intent->status !== 'succeeded') {
            throw ValidationException::withMessages(['payment_intent_id' => "Payment is {$intent->status}, not completed."]);
        }

        $order = processPaymentSuccess([
            'user_id' => $ctx->companyId ?? $ctx->user->id,
            'plan_id' => (int) $data['plan_id'],
            'billing_cycle' => $data['billing_cycle'],
            'payment_method' => 'stripe',
            'coupon_code' => $data['coupon_code'] ?? null,
            'payment_id' => $intent->id,
        ]);

        return response()->json(['status' => 'approved', 'order' => $this->order($order)]);
    }

    /** POST /billing/razorpay/confirm */
    public function razorpayConfirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'razorpay_order_id' => 'required|string',
            'razorpay_payment_id' => 'required|string',
            'razorpay_signature' => 'required|string',
            'plan_id' => 'required|exists:plans,id',
            'billing_cycle' => 'required|in:monthly,yearly',
            'coupon_code' => 'nullable|string',
        ]);
        $ctx = new ApiContext($request->user());
        $settings = PaymentSetting::getUserSettings(User::where('type', 'superadmin')->first()?->id);
        if (empty($settings['razorpay_secret'])) {
            throw ValidationException::withMessages(['gateway' => 'Razorpay is not configured.']);
        }
        $expected = hash_hmac('sha256', $data['razorpay_order_id'] . '|' . $data['razorpay_payment_id'], $settings['razorpay_secret']);
        if (! hash_equals($expected, $data['razorpay_signature'])) {
            throw ValidationException::withMessages(['razorpay_signature' => 'Payment signature verification failed.']);
        }

        $order = processPaymentSuccess([
            'user_id' => $ctx->companyId ?? $ctx->user->id,
            'plan_id' => (int) $data['plan_id'],
            'billing_cycle' => $data['billing_cycle'],
            'payment_method' => 'razorpay',
            'coupon_code' => $data['coupon_code'] ?? null,
            'payment_id' => $data['razorpay_payment_id'],
        ]);

        return response()->json(['status' => 'approved', 'order' => $this->order($order)]);
    }

    /** GET /billing/orders — the caller's own orders. */
    public function orders(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        $orders = PlanOrder::where('user_id', $ctx->companyId ?? $ctx->user->id)
            ->orderByDesc('id')->limit(100)->get()
            ->map(fn ($o) => $this->order($o));

        return response()->json(['orders' => $orders]);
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
        ];
    }
}
