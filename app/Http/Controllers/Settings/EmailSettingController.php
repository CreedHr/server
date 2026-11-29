<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Mail\TestMail;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class EmailSettingController extends Controller
{
    /**
     * Get email settings for the authenticated user.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getEmailSettings()
    {
        $settings = [
            'provider' => getSetting('email_provider', 'smtp'),
            'driver' => getSetting('email_driver', 'smtp'),
            'host' => getSetting('email_host', 'smtp.example.com'),
            'port' => getSetting('email_port', '587'),
            'username' => getSetting('email_username', 'user@example.com'),
            'password' => getSetting('email_password', ''),
            'encryption' => getSetting('email_encryption', 'tls'),
            'fromAddress' => getSetting('email_from_address', 'noreply@example.com'),
            'fromName' => getSetting('email_from_name', config('app.name') . ' System')
        ];

        // Mask password if it exists
        if (!empty($settings['password'])) {
            $settings['password'] = '••••••••••••';
        }

        return response()->json($settings);
    }

    /**
     * Update email settings for the authenticated user.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    public function updateEmailSettings(Request $request)
    {        
        $user = Auth::user();
        $validated = $request->validate([
            'provider' => 'required|string',
            'driver' => 'required|string',
            'host' => 'required|string',
            'port' => 'required|string',
            'username' => 'required|string',
            'password' => 'nullable|string',
            'encryption' => 'required|string',
            'fromAddress' => 'required|email',
            'fromName' => 'required|string',
        ]);
        
        updateSetting('email_provider', $validated['provider']);
        updateSetting('email_driver', $validated['driver']);
        updateSetting('email_host', $validated['host']);
        updateSetting('email_port', $validated['port']);
        updateSetting('email_username', $validated['username']);
        
        // Only update password if provided and not masked
        if (!empty($validated['password']) && $validated['password'] !== '••••••••••••') {
            updateSetting('email_password', $validated['password']);
        }
        
        updateSetting('email_encryption', $validated['encryption']);
        updateSetting('email_from_address', $validated['fromAddress']);
        updateSetting('email_from_name', $validated['fromName']);

        return redirect()->back()->with('success', __('Email settings updated successfully'));
    }

    /**
     * Send a test email.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    public function sendTestEmail(Request $request)
    {
        $validator = Validator::make(
            $request->all(),
            [
                'email' => 'required|email',
                'provider' => 'nullable|string',
                'driver' => 'nullable|string',
                'host' => 'nullable|string',
                'port' => 'nullable|string',
                'username' => 'nullable|string',
                'password' => 'nullable|string',
                'encryption' => 'nullable|string',
                'fromAddress' => 'nullable|email',
                'fromName' => 'nullable|string',
            ]
        );

        if ($validator->fails()) {
            return redirect()->back()->with('error', $validator->errors()->first());
        }

        $savedPassword = getSetting('email_password', '');

        $settings = [
            'provider' => $request->input('provider', getSetting('email_provider', 'smtp')),
            'driver' => $request->input('driver', getSetting('email_driver', 'smtp')),
            'host' => $request->input('host', getSetting('email_host', 'smtp.example.com')),
            'port' => $request->input('port', getSetting('email_port', '587')),
            'username' => $request->input('username', getSetting('email_username', '')),
            'encryption' => $request->input('encryption', getSetting('email_encryption', 'tls')),
            'fromAddress' => $request->input('fromAddress', getSetting('email_from_address', config('mail.from.address'))),
            'fromName' => $request->input('fromName', getSetting('email_from_name', config('app.name'))),
        ];

        $password = $request->input('password');
        if (empty($password) || $password === '••••••••••••') {
            $password = $savedPassword;
        }

        if (empty($settings['host']) || empty($settings['username']) || empty($password)) {
            return redirect()->back()->with('error', __('Please save your email settings before sending a test email.'));
        }
        
        try {
            config([
                'mail.default' => $settings['driver'],
                'mail.mailers.smtp.host' => $settings['host'],
                'mail.mailers.smtp.port' => (int) $settings['port'],
                'mail.mailers.smtp.scheme' => $settings['encryption'] === 'ssl' || (int) $settings['port'] === 465 ? 'smtps' : 'smtp',
                'mail.mailers.smtp.username' => $settings['username'],
                'mail.mailers.smtp.password' => $password,
                'mail.from.address' => $settings['fromAddress'],
                'mail.from.name' => $settings['fromName'],
            ]);

            Mail::purge($settings['driver']);

            Mail::mailer($settings['driver'])->to($request->email)->send(new TestMail());

            return redirect()->back()->with('success', __('Test email sent successfully to :email', ["email" =>  $request->email]));
        } catch (\Exception $e) {
            return redirect()->back()->with('error', __('Failed to send test email: :message' , ["message" => $e->getMessage()]));
        }
    }

    /**
     * Get a setting value for a user.
     *
     * @param  int  $userId
     * @param  string  $key
     * @param  mixed  $default
     * @return mixed
     */

}