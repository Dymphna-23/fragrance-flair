<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
};
$expectFailure = static function (array $environment, string $expectedMessage) use ($assert): string {
    try {
        ff_build_config($environment, [], []);
    } catch (RuntimeException $error) {
        $assert($error->getMessage() === $expectedMessage, 'Configuration error is safe and specific.');
        return $error->getMessage();
    }
    throw new RuntimeException('FAIL: Expected configuration validation to fail.');
};

$defaults = ff_build_config([], [], []);
$assert($defaults['app']['environment'] === 'local', 'Local environment loads by default.');
$assert($defaults['paystack']['enabled'] === false && $defaults['paystack']['mode'] === 'disabled', 'Payment remains disabled by default.');
$assert($defaults['brevo']['enabled'] === false && $defaults['whatsapp']['enabled'] === false, 'Optional messaging providers do not block local configuration.');
$assert($defaults['database'] === ['host' => '127.0.0.1', 'name' => 'fragrance_flair_crm', 'user' => 'root', 'password' => ''], 'Existing local database defaults are preserved.');
$exampleSettings = require __DIR__ . '/../config/settings.local.php.example';
$copiedExampleConfig = ff_build_config([], $exampleSettings, []);
$assert($copiedExampleConfig['database'] === $defaults['database'], 'Copying the empty example preserves current XAMPP database defaults.');

$legacyDbConfig = ff_build_config(
    ['FF_DB_HOST' => 'environment-db', 'FF_DB_NAME' => 'environment-name'],
    ['database' => ['host' => 'settings-db', 'name' => 'settings-name', 'username' => 'settings-user']],
    ['host' => 'legacy-db', 'database' => 'legacy-name', 'username' => 'legacy-user', 'password' => 'legacy-pass']
);
$assert($legacyDbConfig['database']['host'] === 'environment-db', 'FF_DB_* retains precedence over private local settings.');
$assert($legacyDbConfig['database']['name'] === 'environment-name', 'FF_DB_NAME override is preserved.');
$assert($legacyDbConfig['database']['user'] === 'legacy-user' && $legacyDbConfig['database']['password'] === 'legacy-pass', 'Existing database.local.php values remain supported.');

$expectFailure(
    ['FF_ENV' => 'test', 'FF_PAYSTACK_LIVE_PUBLIC_KEY' => 'pk_live_TEST_SENTINEL'],
    'Live Paystack credentials are not permitted outside production.'
);
$expectFailure(
    ['FF_ENV' => 'production', 'FF_DB_HOST' => 'db', 'FF_DB_NAME' => 'db', 'FF_DB_USER' => 'user', 'FF_DB_PASS' => 'pass', 'FF_PAYSTACK_TEST_SECRET_KEY' => 'sk_test_TEST_SENTINEL'],
    'Test Paystack credentials are not permitted in production.'
);
$expectFailure(
    ['FF_ENV' => 'production', 'FF_DB_HOST' => 'db', 'FF_DB_NAME' => 'db', 'FF_DB_USER' => 'user', 'FF_DB_PASS' => 'pass', 'FF_PAYSTACK_TEST_WEBHOOK_SECRET' => 'whsec_TEST_SENTINEL'],
    'Test Paystack credentials are not permitted in production.'
);
$missingPaystackError = $expectFailure(
    ['FF_ENV' => 'test', 'FF_PAYSTACK_ENABLED' => 'true', 'FF_PAYMENT_MODE' => 'test'],
    'Paystack is enabled but its selected credentials are incomplete.'
);
$assert(!str_contains($missingPaystackError, 'SENTINEL'), 'Configuration errors do not include credential values.');
$expectFailure(
    ['FF_ENV' => 'production', 'FF_DB_HOST' => 'db', 'FF_DB_NAME' => 'db', 'FF_DB_USER' => 'user', 'FF_DB_PASS' => 'pass', 'FF_PAYSTACK_ENABLED' => 'true', 'FF_PAYMENT_MODE' => 'live'],
    'Paystack is enabled but its selected credentials are incomplete.'
);

$productionConfig = ff_build_config([
    'FF_ENV' => 'production', 'FF_DEBUG' => 'true',
    'FF_DB_HOST' => 'db', 'FF_DB_NAME' => 'db', 'FF_DB_USER' => 'user', 'FF_DB_PASS' => 'pass',
], [], []);
$assert($productionConfig['app']['debug'] === false, 'Production debug is forced off.');
$assert($productionConfig['webhook']['test_mode'] === false, 'Production webhook mode defaults to live verification.');

$expectFailure(
    ['FF_ENV' => 'test', 'FF_BREVO_ENABLED' => 'true'],
    'Brevo is enabled but its API key or sender settings are incomplete.'
);
$expectFailure(
    ['FF_ENV' => 'test', 'FF_WHATSAPP_ENABLED' => 'true'],
    'WhatsApp is enabled but its API settings are incomplete or invalid.'
);
$expectFailure(
    ['FF_ENV' => 'test', 'FF_WEBHOOKS_ENABLED' => 'true'],
    'Enabled webhooks require a valid HTTPS callback base URL.'
);

// Exercise the public projection with synthetic test-only values and ensure they are omitted.
$publicSafeTestConfig = ff_build_config([
    'FF_ENV' => 'test',
    'FF_PAYSTACK_ENABLED' => 'true',
    'FF_PAYMENT_MODE' => 'test',
    'FF_PAYSTACK_TEST_PUBLIC_KEY' => 'pk_test_SYNTHETIC_SENTINEL',
    'FF_PAYSTACK_TEST_SECRET_KEY' => 'sk_test_SYNTHETIC_SENTINEL',
    'FF_PAYSTACK_TEST_WEBHOOK_SECRET' => 'whsec_SYNTHETIC_SENTINEL',
], [], []);
$publicJson = json_encode(ff_public_config($publicSafeTestConfig), JSON_THROW_ON_ERROR);
$assert(!str_contains($publicJson, 'SYNTHETIC_SENTINEL') && !str_contains($publicJson, 'secret_key') && !str_contains($publicJson, 'webhook_secret'), 'Public config projection omits secrets.');
$assert(str_contains($publicJson, 'payments_simulated') && str_contains($publicJson, 'test'), 'Public config identifies the non-production test context.');

fwrite(STDOUT, "Configuration foundation checks passed: {$checks}.\n");
