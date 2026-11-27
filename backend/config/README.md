# Fragrance Flair server configuration

The application reads configuration from the process environment first, then the private `settings.local.php`, and finally safe development defaults. Existing `FF_DB_*` variables and `database.local.php` remain supported; `FF_DB_*` takes precedence, followed by `database.local.php`, then `settings.local.php` database values.

For local XAMPP overrides, copy `settings.local.php.example` to `settings.local.php`. The local override is ignored by Git and protected by this directory's `.htaccess`. Keep provider secrets empty until configuring the approved integration. Do not put secrets in HTML, JavaScript, public responses, or Git.

Recognized `FF_ENV` values are `local`, `test`, and `production`. The default is `local`. Provider integrations default to disabled, and payment mode defaults to `disabled`. Paystack transaction endpoints are implemented for local/test mode only and refuse to initialize payments in production.

## Environment variable names

| Purpose | Variables |
|---|---|
| Application | `FF_ENV`, `FF_DEBUG`, `FF_BASE_URL`, `FF_APP_NAME` |
| Database | `FF_DB_HOST`, `FF_DB_NAME`, `FF_DB_USER`, `FF_DB_PASS` |
| Paystack | `FF_PAYSTACK_ENABLED`, `FF_PAYMENT_MODE`, `FF_PAYSTACK_TEST_PUBLIC_KEY`, `FF_PAYSTACK_TEST_SECRET_KEY`, `FF_PAYSTACK_TEST_WEBHOOK_SECRET`, `FF_PAYSTACK_LIVE_PUBLIC_KEY`, `FF_PAYSTACK_LIVE_SECRET_KEY` |
| Brevo | `FF_BREVO_ENABLED`, `FF_BREVO_API_KEY`, `FF_BREVO_SENDER_EMAIL`, `FF_BREVO_SENDER_NAME` |
| WhatsApp | `FF_WHATSAPP_ENABLED`, `FF_WHATSAPP_ACCESS_TOKEN`, `FF_WHATSAPP_PHONE_NUMBER_ID`, `FF_WHATSAPP_BUSINESS_ACCOUNT_ID`, `FF_WHATSAPP_WEBHOOK_VERIFY_TOKEN`, `FF_WHATSAPP_API_VERSION` |
| Webhooks | `FF_WEBHOOKS_ENABLED`, `FF_WEBHOOK_BASE_URL`, `FF_WEBHOOK_TEST_MODE` |

## Mode safety

- Local and test environments reject any configured live Paystack keys. If Paystack is enabled there, `FF_PAYMENT_MODE` must be `test`, and both selected credentials must use Paystack's test key prefixes.
- The test webhook signing secret is optional until webhook setup. It must remain private and is rejected in production alongside test API keys.
- Production rejects configured test Paystack keys. If Paystack is enabled there, payment mode must be `live`, both live credentials must be present with live prefixes, and the database must have explicit credentials. Debug is always disabled in production.
- Brevo, WhatsApp, and webhooks remain optional. Each integration validates its required settings only when enabled.
- CRM enquiry email replies use Brevo's transactional email API. To enable them, configure the Brevo API key and a verified sender email/name, then set `FF_BREVO_ENABLED=true`. No email is sent when Brevo is disabled or incomplete. Never test with real customer details unless the business has approved the message.
- Use the standalone CLI sandbox diagnostic below to verify Brevo API access without sending email. Do not test it through the CRM enquiry composer.
- WhatsApp remains disabled until its official Cloud API credentials and webhook setup are configured. The CRM currently displays it as unavailable and does not simulate sends.
- Enabled webhooks require an HTTPS callback base URL. Test webhook mode must be on outside production and off in production.
- `ff_config()` contains secrets and must stay server-side. Use `ff_public_config()` only for a deliberate browser status response; it returns a small allowlist and never includes provider credentials.

For XAMPP, configure environment variables for the Apache process or use the private local PHP settings file. For production hosting, configure production environment variables in the host control panel or use a private server-side config file. Never use the same secret-bearing local file in both environments.

For Paystack test setup, configure `FF_PAYSTACK_ENABLED=true`, `FF_PAYMENT_MODE=test`, `FF_PAYSTACK_TEST_PUBLIC_KEY`, and `FF_PAYSTACK_TEST_SECRET_KEY` in private settings. Add `FF_PAYSTACK_TEST_WEBHOOK_SECRET` when enabling signed webhook delivery, and set `FF_BASE_URL` to the local storefront base URL for the transaction callback. No provider request is sent until test credentials are present and Paystack is explicitly enabled.

Run the focused checks with:

```powershell
& 'C:\xampp\php\php.exe' .\backend\tests\config_foundation_test.php
```

The test does not connect to MySQL or contact provider APIs.

## Brevo sandbox diagnostic

The diagnostic calls Brevo's transactional email endpoint with its sandbox marker. It uses the configured sender and a fixed reserved `.invalid` diagnostic recipient. It does not connect to MySQL or create a CRM message. A successful result means only that Brevo accepted the sandbox request; it does not mean an email was sent or delivered.

To configure the existing private file:

1. Open `backend/config/settings.local.php.example` and save a private copy as `backend/config/settings.local.php` only if that private file does not already exist. Do not replace an existing private file.
2. In `settings.local.php`, keep `app.environment` set to `local`. Keep Paystack disabled with mode `disabled`, and keep WhatsApp disabled.
3. Edit only the existing `brevo` block and enter the API key privately. Use the sender that was verified in Brevo:

```php
'brevo' => [
    'enabled' => true,
    'api_key' => 'YOUR_BREVO_API_KEY',
    'sender_email' => 'fragranceflair88@gmail.com',
    'sender_name' => 'Fragrance Flair',
],
```

Do not paste the key into chat, HTML, JavaScript, source control, or a terminal command. The private file is ignored by Git and denied by the config directory's web-server rule.

Run the diagnostic from PowerShell:

```powershell
cd 'C:\Users\HP\Desktop\fragrance flair'
& 'C:\xampp\php\php.exe' .\backend\scripts\brevo_sandbox_diagnostic.php
```

The command reports sandbox acceptance, authentication failure, provider rejection, configuration error, timeout, connection failure, or an unexpected response. It never prints the key or the provider's raw response. The diagnostic is CLI-only and independent of the enquiry CRM sender. Brevo's sandbox option is documented at [Using sandbox mode](https://developers.brevo.com/docs/using-sandbox-mode).

Run the isolated mocked checks without contacting Brevo:

```powershell
& 'C:\xampp\php\php.exe' .\backend\tests\brevo_sandbox_diagnostic_test.php
& 'C:\xampp\php\php.exe' .\backend\tests\config_foundation_test.php
& 'C:\xampp\php\php.exe' .\backend\tests\inquiry_messaging_test.php
```
