<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use App\Models\PaymentSetting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Payment gateway credentials and on/off switches (formerly Settings\PaymentSettingController).
 * Platform-wide settings owned by the super admin; secrets are masked on read and preserved
 * when the mask is posted back.
 */
class PlatformPaymentsController extends Controller
{
    private const MASK = '••••••••';

    /** gateway id => [label, enabled key, credentials: key => [label, type]] */
    private const GATEWAYS = [
        'manually' => ['Manual / offline', 'is_manually_enabled', []],
        'bank' => ['Bank transfer', 'is_bank_enabled', ['bank_detail' => ['Bank details', 'textarea']]],
        'stripe' => ['Stripe', 'is_stripe_enabled', ['stripe_key' => ['Publishable key', 'text'], 'stripe_secret' => ['Secret key', 'password']]],
        'paypal' => ['PayPal', 'is_paypal_enabled', ['paypal_client_id' => ['Client ID', 'text'], 'paypal_secret_key' => ['Secret', 'password'], 'paypal_mode' => ['Mode (sandbox/live)', 'text']]],
        'razorpay' => ['Razorpay', 'is_razorpay_enabled', ['razorpay_key' => ['Key ID', 'text'], 'razorpay_secret' => ['Key secret', 'password']]],
        'mercadopago' => ['Mercado Pago', 'is_mercadopago_enabled', ['mercadopago_access_token' => ['Access token', 'password'], 'mercadopago_mode' => ['Mode', 'text']]],
        'paystack' => ['Paystack', 'is_paystack_enabled', ['paystack_public_key' => ['Public key', 'text'], 'paystack_secret_key' => ['Secret key', 'password']]],
        'flutterwave' => ['Flutterwave', 'is_flutterwave_enabled', ['flutterwave_public_key' => ['Public key', 'text'], 'flutterwave_secret_key' => ['Secret key', 'password']]],
        'paytabs' => ['PayTabs', 'is_paytabs_enabled', ['paytabs_profile_id' => ['Profile ID', 'text'], 'paytabs_server_key' => ['Server key', 'password'], 'paytabs_region' => ['Region', 'text'], 'paytabs_mode' => ['Mode', 'text']]],
        'skrill' => ['Skrill', 'is_skrill_enabled', ['skrill_merchant_id' => ['Merchant ID', 'text'], 'skrill_secret_word' => ['Secret word', 'password']]],
        'coingate' => ['CoinGate', 'is_coingate_enabled', ['coingate_api_token' => ['API token', 'password'], 'coingate_mode' => ['Mode', 'text']]],
        'payfast' => ['PayFast', 'is_payfast_enabled', ['payfast_merchant_id' => ['Merchant ID', 'text'], 'payfast_merchant_key' => ['Merchant key', 'text'], 'payfast_passphrase' => ['Passphrase', 'password'], 'payfast_mode' => ['Mode', 'text']]],
        'tap' => ['Tap Payments', 'is_tap_enabled', ['tap_secret_key' => ['Secret key', 'password']]],
        'xendit' => ['Xendit', 'is_xendit_enabled', ['xendit_api_key' => ['API key', 'password']]],
        'paytr' => ['PayTR', 'is_paytr_enabled', ['paytr_merchant_id' => ['Merchant ID', 'text'], 'paytr_merchant_key' => ['Merchant key', 'password'], 'paytr_merchant_salt' => ['Merchant salt', 'password']]],
        'mollie' => ['Mollie', 'is_mollie_enabled', ['mollie_api_key' => ['API key', 'password']]],
        'toyyibpay' => ['ToyyibPay', 'is_toyyibpay_enabled', ['toyyibpay_category_code' => ['Category code', 'text'], 'toyyibpay_secret_key' => ['Secret key', 'password']]],
        'paymentwall' => ['Paymentwall', 'is_paymentwall_enabled', ['paymentwall_public_key' => ['Public key', 'text'], 'paymentwall_private_key' => ['Private key', 'password']]],
        'sspay' => ['SSPay', 'is_sspay_enabled', ['sspay_secret_key' => ['Secret key', 'password'], 'sspay_category_code' => ['Category code', 'text']]],
        'benefit' => ['Benefit', 'is_benefit_enabled', ['benefit_public_key' => ['Public key', 'text'], 'benefit_secret_key' => ['Secret key', 'password'], 'benefit_mode' => ['Mode', 'text']]],
        'iyzipay' => ['iyzico', 'is_iyzipay_enabled', ['iyzipay_public_key' => ['Public key', 'text'], 'iyzipay_secret_key' => ['Secret key', 'password'], 'iyzipay_mode' => ['Mode', 'text']]],
        'aamarpay' => ['aamarPay', 'is_aamarpay_enabled', ['aamarpay_store_id' => ['Store ID', 'text'], 'aamarpay_signature' => ['Signature', 'password']]],
        'midtrans' => ['Midtrans', 'is_midtrans_enabled', ['midtrans_secret_key' => ['Server key', 'password'], 'midtrans_mode' => ['Mode', 'text']]],
        'yookassa' => ['YooKassa', 'is_yookassa_enabled', ['yookassa_shop_id' => ['Shop ID', 'text'], 'yookassa_secret_key' => ['Secret key', 'password']]],
        'nepalste' => ['Nepalste', 'is_nepalste_enabled', ['nepalste_public_key' => ['Public key', 'text'], 'nepalste_secret_key' => ['Secret key', 'password'], 'nepalste_mode' => ['Mode', 'text']]],
        'paiement' => ['Paiement', 'is_paiement_enabled', ['paiement_merchant_id' => ['Merchant ID', 'text']]],
        'cinetpay' => ['CinetPay', 'is_cinetpay_enabled', ['cinetpay_site_id' => ['Site ID', 'text'], 'cinetpay_api_key' => ['API key', 'text'], 'cinetpay_secret_key' => ['Secret key', 'password']]],
        'payhere' => ['PayHere', 'is_payhere_enabled', ['payhere_merchant_id' => ['Merchant ID', 'text'], 'payhere_merchant_secret' => ['Merchant secret', 'password'], 'payhere_app_id' => ['App ID', 'text'], 'payhere_app_secret' => ['App secret', 'password'], 'payhere_mode' => ['Mode', 'text']]],
        'fedapay' => ['FedaPay', 'is_fedapay_enabled', ['fedapay_public_key' => ['Public key', 'text'], 'fedapay_secret_key' => ['Secret key', 'password'], 'fedapay_mode' => ['Mode', 'text']]],
        'authorizenet' => ['Authorize.Net', 'is_authorizenet_enabled', ['authorizenet_merchant_id' => ['Merchant ID', 'text'], 'authorizenet_transaction_key' => ['Transaction key', 'password'], 'authorizenet_mode' => ['Mode', 'text']]],
        'khalti' => ['Khalti', 'is_khalti_enabled', ['khalti_public_key' => ['Public key', 'text'], 'khalti_secret_key' => ['Secret key', 'password']]],
        'easebuzz' => ['Easebuzz', 'is_easebuzz_enabled', ['easebuzz_merchant_key' => ['Merchant key', 'text'], 'easebuzz_salt_key' => ['Salt key', 'password'], 'easebuzz_environment' => ['Environment', 'text']]],
        'ozow' => ['Ozow', 'is_ozow_enabled', ['ozow_site_key' => ['Site key', 'text'], 'ozow_private_key' => ['Private key', 'password'], 'ozow_api_key' => ['API key', 'password'], 'ozow_mode' => ['Mode', 'text']]],
        'cashfree' => ['Cashfree', 'is_cashfree_enabled', ['cashfree_public_key' => ['Public key', 'text'], 'cashfree_secret_key' => ['Secret key', 'password'], 'cashfree_mode' => ['Mode', 'text']]],
    ];

    private function superAdminId(): int
    {
        $id = User::where('type', 'superadmin')->first()?->id;
        if (! $id) {
            throw new HttpException(503, 'No super admin account exists.');
        }

        return (int) $id;
    }

    private function authorize(Request $request): void
    {
        if (! (new ApiContext($request->user()))->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }
    }

    /** GET /platform/payments */
    public function index(Request $request): JsonResponse
    {
        $this->authorize($request);
        $stored = PaymentSetting::getUserSettings($this->superAdminId());
        $secrets = $this->secretKeys();

        $gateways = [];
        foreach (self::GATEWAYS as $id => [$label, $enabledKey, $fields]) {
            $values = [];
            foreach ($fields as $key => [$fieldLabel, $type]) {
                $value = $stored[$key] ?? null;
                $values[$key] = ($type === 'password' && $value) ? self::MASK : $value;
            }
            $gateways[] = [
                'id' => $id,
                'label' => $label,
                'enabled' => in_array($stored[$enabledKey] ?? null, ['1', 1, true, 'true'], true),
                'enabledKey' => $enabledKey,
                'fields' => collect($fields)->map(fn ($f, $key) => ['key' => $key, 'label' => $f[0], 'type' => $f[1]])->values(),
                'values' => $values,
            ];
        }

        return response()->json([
            'gateways' => $gateways,
            'additional' => [
                'paypal_mode' => $stored['paypal_mode'] ?? 'sandbox',
            ],
            'enabledMethods' => array_keys(getEnabledPaymentMethods()),
        ]);
    }

    /** PUT /platform/payments */
    public function save(Request $request): JsonResponse
    {
        $this->authorize($request);

        $allowedKeys = [];
        foreach (self::GATEWAYS as [$label, $enabledKey, $fields]) {
            $allowedKeys[$enabledKey] = 'boolean';
            foreach ($fields as $key => [$fieldLabel, $type]) {
                $allowedKeys[$key] = $type === 'textarea' ? 'nullable|string|max:5000' : 'nullable|string|max:1000';
            }
        }

        $input = (array) $request->input('values', $request->all());
        $input = array_intersect_key($input, $allowedKeys);
        Validator::make($input, array_intersect_key($allowedKeys, $input))->validate();

        $stored = PaymentSetting::getUserSettings($this->superAdminId());
        $secrets = $this->secretKeys();
        $userId = $this->superAdminId();

        // validate the prospective state before writing anything
        $errors = [];
        foreach (self::GATEWAYS as $id => [$label, $enabledKey, $fields]) {
            $enabled = array_key_exists($enabledKey, $input)
                ? filter_var($input[$enabledKey], FILTER_VALIDATE_BOOLEAN)
                : in_array($stored[$enabledKey] ?? null, ['1', 1, true, 'true'], true);
            if (! $enabled) {
                continue;
            }
            foreach ($fields as $key => [, $type]) {
                $value = $input[$key] ?? $stored[$key] ?? null;
                if ($type === 'password' && ($value === self::MASK || $value === null || $value === '')) {
                    $value = $stored[$key] ?? null;
                }
                if ($value === null || $value === '') {
                    $errors["values.{$key}"] = "{$label} needs this value before it can be enabled.";
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $saved = [];
        foreach ($input as $key => $value) {
            if (in_array($key, $secrets, true) && ($value === self::MASK || $value === '' || $value === null)) {
                continue; // untouched secret: keep the stored one
            }
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            PaymentSetting::updateOrCreateSetting($userId, $key, $value);
            $saved[] = $key;
        }

        return response()->json([
            'message' => 'Payment settings saved.',
            'saved' => $saved,
            'enabledMethods' => array_keys(getEnabledPaymentMethods()),
        ]);
    }

    /** POST /platform/payments/test — validates the saved configuration (no external call). */
    public function test(Request $request): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate(['gateway' => 'required|string|max:50']);
        $gateway = self::GATEWAYS[$data['gateway']] ?? null;
        if (! $gateway) {
            throw ValidationException::withMessages(['gateway' => 'Unknown gateway.']);
        }
        [, $enabledKey, $fields] = $gateway;
        $stored = PaymentSetting::getUserSettings($this->superAdminId());

        $missing = [];
        foreach ($fields as $key => [, $type]) {
            if ($type === 'password' && ($stored[$key] ?? '') === '') {
                $missing[] = $key;
            }
        }
        $enabled = in_array($stored[$enabledKey] ?? null, ['1', 1, true, 'true'], true);

        return response()->json([
            'gateway' => $data['gateway'],
            'enabled' => $enabled,
            'configured' => empty($missing),
            'missing' => $missing,
            'message' => empty($missing) ? 'Configuration is complete.' : 'Some credentials are missing.',
        ]);
    }

    /** @return string[] */
    private function secretKeys(): array
    {
        $keys = [];
        foreach (self::GATEWAYS as [$label, $enabledKey, $fields]) {
            foreach ($fields as $key => [, $type]) {
                if ($type === 'password') {
                    $keys[] = $key;
                }
            }
        }

        return $keys;
    }
}
