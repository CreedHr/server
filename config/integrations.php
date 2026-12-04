<?php

/*
|--------------------------------------------------------------------------
| Integration registry (single source of truth)
|--------------------------------------------------------------------------
|
| Every third-party integration the HRMS supports is declared here: its category,
| the fields the settings UI renders, and the HTTP (or SMTP/socket) manifest used
| by the provider-independent adapter engine. No credentials, URLs or API keys of a
| tenant are stored here — companies save their own values in `integrations`, encrypted.
|
| Manifest keywords inside URL / header / body templates are replaced with the saved
| config value of the same key, plus the message fields: to, subject, body, prompt,
| messages, system, from, from_name, reply_to.
|
| Adapters: http (JSON/form REST), smtp (SMTP/SES), s3 (AWS SDK), socket (TCP check).
|
*/

$jsonHeaders = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

$messageText = [
    ['key' => 'from_address', 'label' => 'From address', 'type' => 'email', 'required' => true, 'placeholder' => 'hr@company.com'],
    ['key' => 'from_name', 'label' => 'From name', 'type' => 'text', 'placeholder' => 'People Team'],
];

return [

    // Allow provider URLs on loopback/private ranges. Off by default in production (SSRF guard);
    // enable for genuinely internal gateways, biometric servers or on-premise webhooks.
    'allow_private_hosts' => filter_var(env('INTEGRATIONS_ALLOW_PRIVATE_HOSTS', false), FILTER_VALIDATE_BOOLEAN),

    'categories' => [
        'sms' => ['label' => 'SMS', 'description' => 'Transactional SMS for OTPs, approvals and alerts.', 'icon' => 'message-square', 'channel' => 'sms'],
        'whatsapp' => ['label' => 'WhatsApp', 'description' => 'WhatsApp Business messages for employee communication.', 'icon' => 'message-circle', 'channel' => 'whatsapp'],
        'email' => ['label' => 'Email', 'description' => 'SMTP or API-based transactional email.', 'icon' => 'mail', 'channel' => 'email'],
        'ai' => ['label' => 'AI', 'description' => 'Bring your own model for the HR assistant and insights.', 'icon' => 'sparkles', 'channel' => 'ai'],
        'payment' => ['label' => 'Payments', 'description' => 'Collect subscription payments with your own gateway.', 'icon' => 'credit-card', 'channel' => 'payment'],
        'storage' => ['label' => 'Cloud storage', 'description' => 'Store documents and media in your own bucket.', 'icon' => 'hard-drive', 'channel' => 'storage'],
        'auth' => ['label' => 'Authentication', 'description' => 'Corporate identity providers (SSO).', 'icon' => 'shield-check', 'channel' => 'auth'],
        'other' => ['label' => 'Other', 'description' => 'Push, maps, biometric devices, webhooks and custom APIs.', 'icon' => 'plug', 'channel' => 'other'],
    ],

    'providers' => [

        // ------------------------------------------------------------------ SMS
        'twilio_sms' => [
            'slug' => 'twilio_sms', 'name' => 'Twilio', 'vendor' => 'Twilio', 'category' => 'sms', 'adapter' => 'http',
            'description' => 'Twilio Programmable Messaging.',
            'docs_url' => 'https://www.twilio.com/docs/messaging',
            'capabilities' => ['sms', 'delivery_status'],
            'fields' => [
                ['key' => 'account_sid', 'label' => 'Account SID', 'type' => 'text', 'required' => true, 'placeholder' => 'ACxxxxxxxx'],
                ['key' => 'auth_token', 'label' => 'Auth token', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'from', 'label' => 'From number', 'type' => 'text', 'required' => true, 'placeholder' => '+14155550100'],
            ],
            'test' => [
                'method' => 'GET',
                'url' => 'https://api.twilio.com/2010-04-01/Accounts/{account_sid}.json',
                'auth' => ['type' => 'basic', 'username' => 'account_sid', 'password' => 'auth_token'],
            ],
            'send' => [
                'method' => 'POST',
                'url' => 'https://api.twilio.com/2010-04-01/Accounts/{account_sid}/Messages.json',
                'auth' => ['type' => 'basic', 'username' => 'account_sid', 'password' => 'auth_token'],
                'form' => ['To' => '{to}', 'From' => '{from}', 'Body' => '{body}'],
                'response_id' => 'sid',
            ],
        ],
        'msg91' => [
            'slug' => 'msg91', 'name' => 'MSG91', 'vendor' => 'MSG91', 'category' => 'sms', 'adapter' => 'http',
            'description' => 'MSG91 flow-based SMS. The message body is sent as VAR1.',
            'docs_url' => 'https://docs.msg91.com/',
            'capabilities' => ['sms'],
            'fields' => [
                ['key' => 'authkey', 'label' => 'Auth key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'sender_id', 'label' => 'Sender ID', 'type' => 'text', 'required' => true],
                ['key' => 'template_id', 'label' => 'Flow / template ID', 'type' => 'text', 'required' => true],
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'default' => 'https://control.msg91.com'],
            ],
            'test' => [
                'method' => 'GET', 'url' => '{base_url}/api/v5/balance',
                'headers' => ['authkey' => '{authkey}'],
            ],
            'send' => [
                'method' => 'POST', 'url' => '{base_url}/api/v5/flow/',
                'headers' => ['authkey' => '{authkey}'] + $jsonHeaders,
                'json' => [
                    'template_id' => '{template_id}', 'sender' => '{sender_id}', 'short_url' => '0',
                    'recipients' => [['mobiles' => '{to}', 'VAR1' => '{body}']],
                ],
            ],
        ],
        'textlocal' => [
            'slug' => 'textlocal', 'name' => 'Textlocal', 'vendor' => 'Textlocal', 'category' => 'sms', 'adapter' => 'http',
            'description' => 'Textlocal transactional SMS.',
            'docs_url' => 'https://api.textlocal.in/docs/',
            'capabilities' => ['sms'],
            'fields' => [
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'sender', 'label' => 'Sender name', 'type' => 'text', 'required' => true],
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'default' => 'https://api.textlocal.in'],
            ],
            'test' => ['method' => 'POST', 'url' => '{base_url}/balance/', 'form' => ['apikey' => '{api_key}']],
            'send' => [
                'method' => 'POST', 'url' => '{base_url}/send/',
                'form' => ['apikey' => '{api_key}', 'sender' => '{sender}', 'numbers' => '{to}', 'message' => '{body}'],
            ],
        ],
        'custom_sms' => [
            'slug' => 'custom_sms', 'name' => 'Custom SMS gateway', 'vendor' => null, 'category' => 'sms', 'adapter' => 'http',
            'description' => 'Any HTTP SMS gateway. Map the recipient and message fields your provider expects.',
            'capabilities' => ['sms'],
            'fields' => [
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'required' => true, 'placeholder' => 'https://sms.example.com'],
                ['key' => 'send_path', 'label' => 'Send path', 'type' => 'text', 'default' => '/send'],
                ['key' => 'test_path', 'label' => 'Test path (optional)', 'type' => 'text', 'default' => '/balance', 'help' => 'Called with the same auth to verify the connection.'],
                ['key' => 'http_method', 'label' => 'HTTP method', 'type' => 'select', 'options' => ['POST', 'GET'], 'default' => 'POST'],
                ['key' => 'auth_style', 'label' => 'Authentication', 'type' => 'select', 'options' => ['bearer', 'header', 'query', 'none'], 'default' => 'bearer'],
                ['key' => 'auth_header', 'label' => 'API key header', 'type' => 'text', 'default' => 'X-API-KEY', 'showIf' => ['auth_style' => 'header']],
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'secret' => true, 'required' => true],
                ['key' => 'to_field', 'label' => 'Recipient field name', 'type' => 'text', 'default' => 'to'],
                ['key' => 'message_field', 'label' => 'Message field name', 'type' => 'text', 'default' => 'message'],
                ['key' => 'sender_id', 'label' => 'Sender ID (optional)', 'type' => 'text'],
                ['key' => 'extra_params', 'label' => 'Extra parameters (JSON)', 'type' => 'textarea', 'help' => 'Merged into the request body/query, e.g. {"route":"transactional"}'],
            ],
            'test' => [
                'method' => 'GET', 'url' => '{base_url}{test_path}',
                'auth' => ['type' => '{auth_style}', 'header' => '{auth_header}', 'token' => '{api_key}'],
            ],
            'send' => [
                'method' => '{http_method}', 'url' => '{base_url}{send_path}',
                'auth' => ['type' => '{auth_style}', 'header' => '{auth_header}', 'token' => '{api_key}'],
                'form' => ['{to_field}' => '{to}', '{message_field}' => '{body}', 'sender' => '{sender_id}'],
                'extra_json' => '{extra_params}',
            ],
        ],

        // ------------------------------------------------------------------ WhatsApp
        'meta_whatsapp' => [
            'slug' => 'meta_whatsapp', 'name' => 'Meta WhatsApp Cloud API', 'vendor' => 'Meta', 'category' => 'whatsapp', 'adapter' => 'http',
            'description' => 'WhatsApp Business Cloud API text messages.',
            'docs_url' => 'https://developers.facebook.com/docs/whatsapp/cloud-api',
            'capabilities' => ['whatsapp'],
            'fields' => [
                ['key' => 'phone_number_id', 'label' => 'Phone number ID', 'type' => 'text', 'required' => true],
                ['key' => 'access_token', 'label' => 'Access token', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'default' => 'https://graph.facebook.com/v21.0'],
            ],
            'test' => [
                'method' => 'GET', 'url' => '{base_url}/{phone_number_id}?fields=verified_name',
                'auth' => ['type' => 'bearer', 'token' => 'access_token'],
            ],
            'send' => [
                'method' => 'POST', 'url' => '{base_url}/{phone_number_id}/messages',
                'auth' => ['type' => 'bearer', 'token' => 'access_token'],
                'headers' => $jsonHeaders,
                'json' => [
                    'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => '{to}',
                    'type' => 'text', 'text' => ['preview_url' => false, 'body' => '{body}'],
                ],
                'response_id' => 'messages.0.id',
            ],
        ],
        'twilio_whatsapp' => [
            'slug' => 'twilio_whatsapp', 'name' => 'Twilio WhatsApp', 'vendor' => 'Twilio', 'category' => 'whatsapp', 'adapter' => 'http',
            'description' => 'Twilio WhatsApp sender (whatsapp: prefixed numbers).',
            'docs_url' => 'https://www.twilio.com/docs/whatsapp',
            'capabilities' => ['whatsapp'],
            'fields' => [
                ['key' => 'account_sid', 'label' => 'Account SID', 'type' => 'text', 'required' => true],
                ['key' => 'auth_token', 'label' => 'Auth token', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'from', 'label' => 'WhatsApp sender', 'type' => 'text', 'required' => true, 'placeholder' => '+14155550100'],
            ],
            'test' => [
                'method' => 'GET', 'url' => 'https://api.twilio.com/2010-04-01/Accounts/{account_sid}.json',
                'auth' => ['type' => 'basic', 'username' => 'account_sid', 'password' => 'auth_token'],
            ],
            'send' => [
                'method' => 'POST', 'url' => 'https://api.twilio.com/2010-04-01/Accounts/{account_sid}/Messages.json',
                'auth' => ['type' => 'basic', 'username' => 'account_sid', 'password' => 'auth_token'],
                'form' => ['To' => 'whatsapp:{to}', 'From' => 'whatsapp:{from}', 'Body' => '{body}'],
                'response_id' => 'sid',
            ],
        ],
        'custom_whatsapp' => [
            'slug' => 'custom_whatsapp', 'name' => 'Custom WhatsApp provider', 'vendor' => null, 'category' => 'whatsapp', 'adapter' => 'http',
            'description' => 'Any WhatsApp Business API endpoint.',
            'capabilities' => ['whatsapp'],
            'fields' => [
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'required' => true],
                ['key' => 'send_path', 'label' => 'Send path', 'type' => 'text', 'default' => '/messages'],
                ['key' => 'test_path', 'label' => 'Test path', 'type' => 'text', 'default' => '/status'],
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'auth_style', 'label' => 'Authentication', 'type' => 'select', 'options' => ['bearer', 'header', 'query', 'none'], 'default' => 'bearer'],
                ['key' => 'auth_header', 'label' => 'API key header', 'type' => 'text', 'default' => 'X-API-KEY'],
                ['key' => 'to_field', 'label' => 'Recipient field name', 'type' => 'text', 'default' => 'to'],
                ['key' => 'message_field', 'label' => 'Message field name', 'type' => 'text', 'default' => 'body'],
            ],
            'test' => [
                'method' => 'GET', 'url' => '{base_url}{test_path}',
                'auth' => ['type' => '{auth_style}', 'header' => '{auth_header}', 'token' => '{api_key}'],
            ],
            'send' => [
                'method' => 'POST', 'url' => '{base_url}{send_path}',
                'auth' => ['type' => '{auth_style}', 'header' => '{auth_header}', 'token' => '{api_key}'],
                'form' => ['{to_field}' => '{to}', '{message_field}' => '{body}'],
            ],
        ],

        // ------------------------------------------------------------------ Email
        'smtp' => [
            'slug' => 'smtp', 'name' => 'SMTP', 'vendor' => null, 'category' => 'email', 'adapter' => 'smtp',
            'description' => 'Any SMTP-compatible mail server (Gmail, Zoho, Postmark SMTP, custom).',
            'capabilities' => ['email'],
            'fields' => array_merge([
                ['key' => 'host', 'label' => 'SMTP host', 'type' => 'text', 'required' => true, 'placeholder' => 'smtp.example.com'],
                ['key' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => '587', 'required' => true],
                ['key' => 'encryption', 'label' => 'Encryption', 'type' => 'select', 'options' => ['tls', 'ssl', 'none'], 'default' => 'tls'],
                ['key' => 'username', 'label' => 'Username', 'type' => 'text'],
                ['key' => 'password', 'label' => 'Password', 'type' => 'password', 'secret' => true],
            ], $messageText),
            'test' => ['smtp' => true],
        ],
        'amazon_ses' => [
            'slug' => 'amazon_ses', 'name' => 'Amazon SES', 'vendor' => 'AWS', 'category' => 'email', 'adapter' => 'ses',
            'description' => 'Amazon SES SMTP credentials (IAM SMTP username and password).',
            'docs_url' => 'https://docs.aws.amazon.com/ses/latest/dg/smtp-credentials.html',
            'capabilities' => ['email'],
            'fields' => array_merge([
                ['key' => 'region', 'label' => 'AWS region', 'type' => 'text', 'default' => 'us-east-1', 'required' => true],
                ['key' => 'username', 'label' => 'SMTP username', 'type' => 'text', 'required' => true],
                ['key' => 'password', 'label' => 'SMTP password', 'type' => 'password', 'required' => true, 'secret' => true],
            ], $messageText),
            'test' => ['smtp' => true],
        ],
        'sendgrid' => [
            'slug' => 'sendgrid', 'name' => 'SendGrid', 'vendor' => 'Twilio', 'category' => 'email', 'adapter' => 'http',
            'description' => 'SendGrid v3 Mail Send API.',
            'docs_url' => 'https://docs.sendgrid.com/api-reference/mail-send/mail-send',
            'capabilities' => ['email'],
            'fields' => array_merge([
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'required' => true, 'secret' => true],
            ], $messageText),
            'test' => ['method' => 'GET', 'url' => 'https://api.sendgrid.com/v3/user/account', 'auth' => ['type' => 'bearer', 'token' => 'api_key']],
            'send' => [
                'method' => 'POST', 'url' => 'https://api.sendgrid.com/v3/mail/send',
                'auth' => ['type' => 'bearer', 'token' => 'api_key'], 'headers' => $jsonHeaders,
                'json' => [
                    'personalizations' => [['to' => [['email' => '{to}']]]],
                    'from' => ['email' => '{from}', 'name' => '{from_name}'],
                    'subject' => '{subject}',
                    'content' => [['type' => 'text/plain', 'value' => '{body}']],
                ],
                'response_id' => 'x-message-id',
                'ok_statuses' => [200, 201, 202],
            ],
        ],
        'mailgun' => [
            'slug' => 'mailgun', 'name' => 'Mailgun', 'vendor' => 'Mailgun', 'category' => 'email', 'adapter' => 'http',
            'description' => 'Mailgun messages API.',
            'docs_url' => 'https://documentation.mailgun.com/',
            'capabilities' => ['email'],
            'fields' => array_merge([
                ['key' => 'api_key', 'label' => 'Private API key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'domain', 'label' => 'Sending domain', 'type' => 'text', 'required' => true],
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'default' => 'https://api.mailgun.net'],
            ], $messageText),
            'test' => [
                'method' => 'GET', 'url' => '{base_url}/v3/domains',
                'auth' => ['type' => 'basic', 'username_literal' => 'api', 'password' => 'api_key'],
            ],
            'send' => [
                'method' => 'POST', 'url' => '{base_url}/v3/{domain}/messages',
                'auth' => ['type' => 'basic', 'username_literal' => 'api', 'password' => 'api_key'],
                'form' => ['from' => '{from_name} <{from}>', 'to' => '{to}', 'subject' => '{subject}', 'text' => '{body}'],
            ],
        ],

        // ------------------------------------------------------------------ AI
        'openai' => [
            'slug' => 'openai', 'name' => 'OpenAI', 'vendor' => 'OpenAI', 'category' => 'ai', 'adapter' => 'http',
            'description' => 'OpenAI chat completions (GPT models).',
            'docs_url' => 'https://platform.openai.com/docs/api-reference',
            'capabilities' => ['chat', 'summarize'],
            'fields' => [
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'default' => 'gpt-4o-mini', 'required' => true],
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'default' => 'https://api.openai.com/v1'],
                ['key' => 'max_tokens', 'label' => 'Max output tokens', 'type' => 'number', 'default' => '800'],
                ['key' => 'temperature', 'label' => 'Temperature', 'type' => 'number', 'default' => '0.3'],
            ],
            'test' => ['method' => 'GET', 'url' => '{base_url}/models', 'auth' => ['type' => 'bearer', 'token' => 'api_key']],
            'send' => [
                'method' => 'POST', 'url' => '{base_url}/chat/completions',
                'auth' => ['type' => 'bearer', 'token' => 'api_key'], 'headers' => $jsonHeaders,
                'json' => [
                    'model' => '{model}', 'messages' => '{messages}', 'max_tokens' => '{max_tokens}', 'temperature' => '{temperature}',
                ],
                'response_text' => 'choices.0.message.content', 'response_id' => 'id',
                'usage_path' => 'usage.total_tokens',
            ],
        ],
        'anthropic' => [
            'slug' => 'anthropic', 'name' => 'Anthropic Claude', 'vendor' => 'Anthropic', 'category' => 'ai', 'adapter' => 'http',
            'description' => 'Anthropic Messages API.',
            'docs_url' => 'https://docs.anthropic.com/en/api/messages',
            'capabilities' => ['chat', 'summarize'],
            'fields' => [
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'default' => 'claude-3-5-sonnet-latest', 'required' => true],
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'default' => 'https://api.anthropic.com/v1'],
                ['key' => 'max_tokens', 'label' => 'Max output tokens', 'type' => 'number', 'default' => '800'],
            ],
            'test' => [
                'method' => 'GET', 'url' => '{base_url}/models',
                'headers' => ['x-api-key' => '{api_key}', 'anthropic-version' => '2023-06-01'],
            ],
            'send' => [
                'method' => 'POST', 'url' => '{base_url}/messages',
                'headers' => ['x-api-key' => '{api_key}', 'anthropic-version' => '2023-06-01'] + $jsonHeaders,
                'json' => ['model' => '{model}', 'max_tokens' => '{max_tokens}', 'system' => '{system}', 'messages' => '{messages}'],
                'response_text' => 'content.0.text', 'response_id' => 'id', 'usage_path' => 'usage.output_tokens',
            ],
        ],
        'gemini' => [
            'slug' => 'gemini', 'name' => 'Google Gemini', 'vendor' => 'Google', 'category' => 'ai', 'adapter' => 'http',
            'description' => 'Google Generative Language API.',
            'docs_url' => 'https://ai.google.dev/api',
            'capabilities' => ['chat'],
            'fields' => [
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'default' => 'gemini-1.5-flash', 'required' => true],
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'default' => 'https://generativelanguage.googleapis.com/v1beta'],
                ['key' => 'max_tokens', 'label' => 'Max output tokens', 'type' => 'number', 'default' => '800'],
            ],
            'test' => ['method' => 'GET', 'url' => '{base_url}/models?key={api_key}'],
            'send' => [
                'method' => 'POST', 'url' => '{base_url}/models/{model}:generateContent?key={api_key}',
                'headers' => $jsonHeaders,
                'json' => [
                    'systemInstruction' => ['parts' => [['text' => '{system}']]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => '{prompt}']]]],
                    'generationConfig' => ['maxOutputTokens' => '{max_tokens}', 'temperature' => 0.3],
                ],
                'response_text' => 'candidates.0.content.parts.0.text',
                'usage_path' => 'usageMetadata.totalTokenCount',
            ],
        ],
        'openai_compatible' => [
            'slug' => 'openai_compatible', 'name' => 'OpenAI-compatible API', 'vendor' => null, 'category' => 'ai', 'adapter' => 'http',
            'description' => 'Any OpenAI-compatible chat endpoint (self-hosted vLLM, Groq, Azure, LiteLLM…).',
            'capabilities' => ['chat'],
            'fields' => [
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'required' => true, 'placeholder' => 'https://llm.example.com/v1'],
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'required' => true],
                ['key' => 'max_tokens', 'label' => 'Max output tokens', 'type' => 'number', 'default' => '800'],
            ],
            'test' => ['method' => 'GET', 'url' => '{base_url}/models', 'auth' => ['type' => 'bearer', 'token' => 'api_key']],
            'send' => [
                'method' => 'POST', 'url' => '{base_url}/chat/completions',
                'auth' => ['type' => 'bearer', 'token' => 'api_key'], 'headers' => $jsonHeaders,
                'json' => ['model' => '{model}', 'messages' => '{messages}', 'max_tokens' => '{max_tokens}', 'temperature' => '0.3'],
                'response_text' => 'choices.0.message.content', 'usage_path' => 'usage.total_tokens',
            ],
        ],

        // ------------------------------------------------------------------ Payments
        'razorpay' => [
            'slug' => 'razorpay', 'name' => 'Razorpay', 'vendor' => 'Razorpay', 'category' => 'payment', 'adapter' => 'http',
            'description' => 'Razorpay key ID and secret for subscription checkout.',
            'docs_url' => 'https://razorpay.com/docs/api/',
            'capabilities' => ['checkout'],
            'fields' => [
                ['key' => 'key_id', 'label' => 'Key ID', 'type' => 'text', 'required' => true],
                ['key' => 'key_secret', 'label' => 'Key secret', 'type' => 'password', 'required' => true, 'secret' => true],
            ],
            'test' => [
                'method' => 'GET', 'url' => 'https://api.razorpay.com/v1/payments?count=1',
                'auth' => ['type' => 'basic', 'username' => 'key_id', 'password' => 'key_secret'],
            ],
        ],
        'stripe' => [
            'slug' => 'stripe', 'name' => 'Stripe', 'vendor' => 'Stripe', 'category' => 'payment', 'adapter' => 'http',
            'description' => 'Stripe secret key for Checkout and Billing.',
            'docs_url' => 'https://docs.stripe.com/api',
            'capabilities' => ['checkout', 'webhook'],
            'fields' => [
                ['key' => 'secret_key', 'label' => 'Secret key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'webhook_secret', 'label' => 'Webhook signing secret', 'type' => 'password', 'secret' => true],
            ],
            'test' => ['method' => 'GET', 'url' => 'https://api.stripe.com/v1/balance', 'auth' => ['type' => 'bearer', 'token' => 'secret_key']],
        ],
        'paypal' => [
            'slug' => 'paypal', 'name' => 'PayPal', 'vendor' => 'PayPal', 'category' => 'payment', 'adapter' => 'http',
            'description' => 'PayPal REST app credentials.',
            'docs_url' => 'https://developer.paypal.com/api/rest/',
            'capabilities' => ['checkout'],
            'fields' => [
                ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => true],
                ['key' => 'client_secret', 'label' => 'Client secret', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'base_url', 'label' => 'API base URL', 'type' => 'text', 'default' => 'https://api-m.sandbox.paypal.com', 'help' => 'Use https://api-m.paypal.com for live.'],
            ],
            'test' => [
                'method' => 'POST', 'url' => '{base_url}/v1/oauth2/token',
                'auth' => ['type' => 'basic', 'username' => 'client_id', 'password' => 'client_secret'],
                'form' => ['grant_type' => 'client_credentials'],
            ],
        ],

        // ------------------------------------------------------------------ Storage
        'amazon_s3' => [
            'slug' => 'amazon_s3', 'name' => 'Amazon S3', 'vendor' => 'AWS', 'category' => 'storage', 'adapter' => 's3',
            'description' => 'S3 bucket for documents, avatars and payslips.',
            'docs_url' => 'https://docs.aws.amazon.com/s3/',
            'capabilities' => ['storage'],
            'fields' => [
                ['key' => 'access_key', 'label' => 'Access key ID', 'type' => 'text', 'required' => true],
                ['key' => 'secret_key', 'label' => 'Secret access key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'region', 'label' => 'Region', 'type' => 'text', 'default' => 'us-east-1', 'required' => true],
                ['key' => 'bucket', 'label' => 'Bucket', 'type' => 'text', 'required' => true],
                ['key' => 'root', 'label' => 'Root folder', 'type' => 'text', 'default' => 'media'],
            ],
        ],
        'cloudinary' => [
            'slug' => 'cloudinary', 'name' => 'Cloudinary', 'vendor' => 'Cloudinary', 'category' => 'storage', 'adapter' => 'http',
            'description' => 'Cloudinary media storage and transforms.',
            'docs_url' => 'https://cloudinary.com/documentation/admin_api',
            'capabilities' => ['storage', 'image_transform'],
            'fields' => [
                ['key' => 'cloud_name', 'label' => 'Cloud name', 'type' => 'text', 'required' => true],
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'text', 'required' => true],
                ['key' => 'api_secret', 'label' => 'API secret', 'type' => 'password', 'required' => true, 'secret' => true],
            ],
            'test' => [
                'method' => 'GET', 'url' => 'https://api.cloudinary.com/v1_1/{cloud_name}/usage',
                'auth' => ['type' => 'basic', 'username' => 'api_key', 'password' => 'api_secret'],
            ],
        ],
        's3_compatible' => [
            'slug' => 's3_compatible', 'name' => 'S3-compatible storage', 'vendor' => null, 'category' => 'storage', 'adapter' => 's3',
            'description' => 'MinIO, Wasabi, Backblaze B2, DigitalOcean Spaces or any S3-compatible endpoint.',
            'capabilities' => ['storage'],
            'fields' => [
                ['key' => 'endpoint', 'label' => 'Endpoint URL', 'type' => 'text', 'required' => true, 'placeholder' => 'https://s3.example.com'],
                ['key' => 'region', 'label' => 'Region', 'type' => 'text', 'default' => 'us-east-1'],
                ['key' => 'bucket', 'label' => 'Bucket', 'type' => 'text', 'required' => true],
                ['key' => 'access_key', 'label' => 'Access key ID', 'type' => 'text', 'required' => true],
                ['key' => 'secret_key', 'label' => 'Secret access key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'path_style', 'label' => 'Path-style URLs', 'type' => 'switch'],
            ],
        ],

        // ------------------------------------------------------------------ Auth
        'google_oauth' => [
            'slug' => 'google_oauth', 'name' => 'Google OAuth', 'vendor' => 'Google', 'category' => 'auth', 'adapter' => 'http',
            'description' => 'Google Workspace single sign-on.',
            'docs_url' => 'https://developers.google.com/identity/protocols/oauth2',
            'capabilities' => ['sso'],
            'fields' => [
                ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => true],
                ['key' => 'client_secret', 'label' => 'Client secret', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'redirect_uri', 'label' => 'Redirect URI', 'type' => 'text', 'required' => true, 'placeholder' => 'https://app.example.com/auth/google/callback'],
            ],
            'test' => ['method' => 'GET', 'url' => 'https://accounts.google.com/.well-known/openid-configuration'],
        ],
        'microsoft_oauth' => [
            'slug' => 'microsoft_oauth', 'name' => 'Microsoft Entra ID', 'vendor' => 'Microsoft', 'category' => 'auth', 'adapter' => 'http',
            'description' => 'Microsoft Entra ID (Azure AD) single sign-on.',
            'docs_url' => 'https://learn.microsoft.com/entra/identity-platform/',
            'capabilities' => ['sso'],
            'fields' => [
                ['key' => 'tenant', 'label' => 'Tenant', 'type' => 'text', 'default' => 'common', 'required' => true],
                ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => true],
                ['key' => 'client_secret', 'label' => 'Client secret', 'type' => 'password', 'required' => true, 'secret' => true],
                ['key' => 'redirect_uri', 'label' => 'Redirect URI', 'type' => 'text', 'required' => true],
            ],
            'test' => ['method' => 'GET', 'url' => 'https://login.microsoftonline.com/{tenant}/v2.0/.well-known/openid-configuration'],
        ],
        'custom_oidc' => [
            'slug' => 'custom_oidc', 'name' => 'Custom OIDC provider', 'vendor' => null, 'category' => 'auth', 'adapter' => 'http',
            'description' => 'Any OpenID Connect identity provider (Okta, Keycloak, Auth0…).',
            'capabilities' => ['sso'],
            'fields' => [
                ['key' => 'issuer', 'label' => 'Issuer URL', 'type' => 'text', 'required' => true],
                ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => true],
                ['key' => 'client_secret', 'label' => 'Client secret', 'type' => 'password', 'secret' => true],
                ['key' => 'redirect_uri', 'label' => 'Redirect URI', 'type' => 'text', 'required' => true],
            ],
            'test' => ['method' => 'GET', 'url' => '{issuer}/.well-known/openid-configuration'],
        ],

        // ------------------------------------------------------------------ Other
        'onesignal' => [
            'slug' => 'onesignal', 'name' => 'OneSignal push', 'vendor' => 'OneSignal', 'category' => 'other', 'adapter' => 'http',
            'description' => 'Mobile and web push notifications.',
            'docs_url' => 'https://documentation.onesignal.com/reference',
            'capabilities' => ['push'],
            'fields' => [
                ['key' => 'app_id', 'label' => 'App ID', 'type' => 'text', 'required' => true],
                ['key' => 'rest_api_key', 'label' => 'REST API key', 'type' => 'password', 'required' => true, 'secret' => true],
            ],
            'test' => ['method' => 'GET', 'url' => 'https://api.onesignal.com/apps/{app_id}', 'auth' => ['type' => 'header', 'header' => 'Authorization', 'value' => 'Key {rest_api_key}']],
            'send' => [
                'method' => 'POST', 'url' => 'https://api.onesignal.com/notifications',
                'auth' => ['type' => 'header', 'header' => 'Authorization', 'value' => 'Key {rest_api_key}'],
                'headers' => $jsonHeaders,
                'json' => ['app_id' => '{app_id}', 'include_subscription_ids' => ['{to}'], 'headings' => ['en' => '{subject}'], 'contents' => ['en' => '{body}']],
                'response_id' => 'id',
            ],
        ],
        'google_maps' => [
            'slug' => 'google_maps', 'name' => 'Google Maps', 'vendor' => 'Google', 'category' => 'other', 'adapter' => 'http',
            'description' => 'Geocoding for attendance locations and branch addresses.',
            'docs_url' => 'https://developers.google.com/maps/documentation/geocoding',
            'capabilities' => ['geocoding'],
            'fields' => [
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'required' => true, 'secret' => true],
            ],
            'test' => [
                'method' => 'GET', 'url' => 'https://maps.googleapis.com/maps/api/geocode/json?address=1+Market+Street&key={api_key}',
                'expect' => ['path' => 'status', 'in' => ['OK', 'ZERO_RESULTS']],
            ],
        ],
        'biometric_device' => [
            'slug' => 'biometric_device', 'name' => 'Biometric device', 'vendor' => null, 'category' => 'other', 'adapter' => 'socket',
            'description' => 'ZKTeco / TCP attendance terminal reachability check.',
            'capabilities' => ['attendance_device'],
            'fields' => [
                ['key' => 'host', 'label' => 'Device host / IP', 'type' => 'text', 'required' => true],
                ['key' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => '4370', 'required' => true],
                ['key' => 'serial', 'label' => 'Device serial', 'type' => 'text'],
            ],
        ],
        'webhook' => [
            'slug' => 'webhook', 'name' => 'Signed webhook', 'vendor' => null, 'category' => 'other', 'adapter' => 'http',
            'description' => 'POST HRMS events to your endpoint with an HMAC signature.',
            'capabilities' => ['webhook'],
            'fields' => [
                ['key' => 'url', 'label' => 'Endpoint URL', 'type' => 'text', 'required' => true, 'placeholder' => 'https://hooks.example.com/hrms'],
                ['key' => 'secret', 'label' => 'Signing secret', 'type' => 'password', 'secret' => true, 'help' => 'Sent as X-HRMS-Signature: sha256=<hmac of the JSON body>.'],
            ],
            'test' => [
                'method' => 'POST', 'url' => '{url}', 'headers' => $jsonHeaders,
                'json' => ['event' => 'integration.test', 'sent_at' => 'now'],
                'signature' => ['header' => 'X-HRMS-Signature', 'secret' => 'secret'],
            ],
            'send' => [
                'method' => 'POST', 'url' => '{url}', 'headers' => $jsonHeaders,
                'json' => ['event' => '{event}', 'to' => '{to}', 'subject' => '{subject}', 'body' => '{body}'],
                'signature' => ['header' => 'X-HRMS-Signature', 'secret' => 'secret'],
            ],
        ],
        'custom_rest' => [
            'slug' => 'custom_rest', 'name' => 'Custom REST API', 'vendor' => null, 'category' => 'other', 'adapter' => 'http',
            'description' => 'Probe any REST API you rely on (payroll bank file upload, background checks…).',
            'capabilities' => ['custom'],
            'fields' => [
                ['key' => 'base_url', 'label' => 'Base URL', 'type' => 'text', 'required' => true],
                ['key' => 'test_path', 'label' => 'Health path', 'type' => 'text', 'default' => '/health'],
                ['key' => 'auth_style', 'label' => 'Authentication', 'type' => 'select', 'options' => ['bearer', 'header', 'query', 'none'], 'default' => 'bearer'],
                ['key' => 'auth_header', 'label' => 'API key header', 'type' => 'text', 'default' => 'Authorization'],
                ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'secret' => true],
                ['key' => 'extra_headers', 'label' => 'Extra headers (JSON)', 'type' => 'textarea', 'help' => 'e.g. {"X-Tenant":"acme"}'],
            ],
            'test' => [
                'method' => 'GET', 'url' => '{base_url}{test_path}',
                'auth' => ['type' => '{auth_style}', 'header' => '{auth_header}', 'token' => '{api_key}'],
                'extra_headers' => '{extra_headers}',
            ],
        ],
    ],

    /*
    | Notification templates seeded once as platform defaults (company can override).
    | Placeholders: {{employee}} {{company}} {{leave_type}} {{from}} {{to}} {{days}} {{status}} {{url}}
    */
    'templates' => [
        'leave.approved' => [
            'email' => [
                'subject' => 'Your {{leave_type}} leave was approved',
                'body' => "Hi {{employee}},\n\nYour {{leave_type}} leave from {{from}} to {{to}} ({{days}} day(s)) has been approved by {{company}}.\n\nYou can view the details in your HRMS account.",
            ],
            'sms' => ['body' => '{{company}}: your {{leave_type}} leave {{from}} to {{to}} is approved.'],
            'whatsapp' => ['body' => 'Hi {{employee}}, your {{leave_type}} leave ({{from}} – {{to}}) has been approved by {{company}}.'],
        ],
        'leave.rejected' => [
            'email' => [
                'subject' => 'Your {{leave_type}} leave request was declined',
                'body' => "Hi {{employee}},\n\nYour {{leave_type}} leave from {{from}} to {{to}} was not approved.\n\nPlease contact your manager for details.",
            ],
            'sms' => ['body' => '{{company}}: your {{leave_type}} leave {{from}} to {{to}} was declined.'],
        ],
        'payroll.payslip_ready' => [
            'email' => [
                'subject' => 'Your payslip for {{from}} is ready',
                'body' => "Hi {{employee}},\n\nYour payslip for {{from}} is available in {{company}} HRMS.\n\nOpen My Pay to download it.",
            ],
            'sms' => ['body' => '{{company}}: your payslip for {{from}} is ready in the HRMS app.'],
        ],
        'employee.welcome' => [
            'email' => [
                'subject' => 'Welcome to {{company}}',
                'body' => "Hi {{employee}},\n\nYour {{company}} HRMS account is ready. Sign in with your email to see your profile, attendance, leave and payslips.",
            ],
        ],
    ],
];
