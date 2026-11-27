<?php
/**
 * Central server-side configuration for Fragrance Flair.
 * Environment variables take precedence over private local configuration files.
 * Never serialize the result of ff_config() into a public response.
 */
declare(strict_types=1);

function ff_config_bool(mixed $value, bool $default = false): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if ($value === null || $value === '') {
        return $default;
    }
    $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($parsed === null) {
        throw new RuntimeException('Invalid boolean configuration value.');
    }
    return $parsed;
}

/** Build and validate configuration. Optional arguments make safety checks testable without changing process environment. */
function ff_build_config(?array $environment = null, ?array $private = null, ?array $legacyDatabase = null): array
{
    if ($environment === null) {
        $environment = [];
        foreach ([
            'FF_ENV', 'FF_DEBUG', 'FF_BASE_URL', 'FF_APP_NAME',
            'FF_DB_HOST', 'FF_DB_NAME', 'FF_DB_USER', 'FF_DB_PASS',
            'FF_PAYSTACK_ENABLED', 'FF_PAYMENT_MODE',
            'FF_PAYSTACK_TEST_PUBLIC_KEY', 'FF_PAYSTACK_TEST_SECRET_KEY', 'FF_PAYSTACK_TEST_WEBHOOK_SECRET',
            'FF_PAYSTACK_LIVE_PUBLIC_KEY', 'FF_PAYSTACK_LIVE_SECRET_KEY',
            'FF_BREVO_ENABLED', 'FF_BREVO_API_KEY', 'FF_BREVO_SENDER_EMAIL', 'FF_BREVO_SENDER_NAME',
            'FF_WHATSAPP_ENABLED', 'FF_WHATSAPP_ACCESS_TOKEN', 'FF_WHATSAPP_PHONE_NUMBER_ID',
            'FF_WHATSAPP_BUSINESS_ACCOUNT_ID', 'FF_WHATSAPP_WEBHOOK_VERIFY_TOKEN', 'FF_WHATSAPP_API_VERSION',
            'FF_WEBHOOKS_ENABLED', 'FF_WEBHOOK_BASE_URL', 'FF_WEBHOOK_TEST_MODE',
        ] as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $environment[$name] = $value;
            }
        }
    }

    if ($private === null) {
        $privateFile = __DIR__ . '/settings.local.php';
        $private = is_file($privateFile) ? require $privateFile : [];
    }
    if (!is_array($private)) {
        throw new RuntimeException('Private settings must return an array.');
    }
    if ($legacyDatabase === null) {
        $legacyFile = __DIR__ . '/database.local.php';
        $legacyDatabase = is_file($legacyFile) ? require $legacyFile : [];
    }
    if (!is_array($legacyDatabase)) {
        throw new RuntimeException('Local database settings must return an array.');
    }

    $read = static function (string $environmentName, array $path, mixed $default = '') use ($environment, $private): mixed {
        if (array_key_exists($environmentName, $environment) && $environment[$environmentName] !== '') {
            return $environment[$environmentName];
        }
        $cursor = $private;
        foreach ($path as $part) {
            if (!is_array($cursor) || !array_key_exists($part, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$part];
        }
        return $cursor;
    };

    $environmentName = strtolower(trim((string) $read('FF_ENV', ['app', 'environment'], 'local')));
    if (!in_array($environmentName, ['local', 'test', 'production'], true)) {
        throw new RuntimeException('FF_ENV must be local, test, or production.');
    }
    $production = $environmentName === 'production';
    $debug = ff_config_bool($read('FF_DEBUG', ['app', 'debug'], false), false) && !$production;
    $baseUrl = trim((string) $read('FF_BASE_URL', ['app', 'base_url'], ''));
    if ($baseUrl !== '' && filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
        throw new RuntimeException('FF_BASE_URL must be a valid absolute URL.');
    }
    if ($baseUrl !== '' && (parse_url($baseUrl, PHP_URL_USER) !== null || parse_url($baseUrl, PHP_URL_PASS) !== null)) {
        throw new RuntimeException('FF_BASE_URL must not contain URL credentials.');
    }
    if ($production && $baseUrl !== '' && strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME)) !== 'https') {
        throw new RuntimeException('Production FF_BASE_URL must use HTTPS.');
    }

    // Keep the existing FF_DB_* and database.local.php behavior and precedence.
    $dbValue = static function (string $envKey, string $privateKey, string $default = '') use ($environment, $private, $legacyDatabase, $production): string {
        if (isset($environment[$envKey]) && (string) $environment[$envKey] !== '') {
            return (string) $environment[$envKey];
        }
        if (array_key_exists($privateKey, $legacyDatabase)) {
            return (string) $legacyDatabase[$privateKey];
        }
        if (isset($private['database']) && is_array($private['database']) && array_key_exists($privateKey, $private['database'])) {
            $privateValue = (string) $private['database'][$privateKey];
            if ($privateValue !== '' || $privateKey === 'password') {
                return $privateValue;
            }
        }
        if ($production && in_array($privateKey, ['host', 'database', 'username'], true)) {
            return '';
        }
        return $default;
    };
    $database = [
        'host' => $dbValue('FF_DB_HOST', 'host', '127.0.0.1'),
        'name' => $dbValue('FF_DB_NAME', 'database', 'fragrance_flair_crm'),
        'user' => $dbValue('FF_DB_USER', 'username', 'root'),
        'password' => $dbValue('FF_DB_PASS', 'password', ''),
    ];
    if ($database['host'] === '' || $database['name'] === '' || $database['user'] === '' || ($production && $database['password'] === '')) {
        throw new RuntimeException('Database settings are incomplete for the selected environment.');
    }

    $paymentMode = strtolower(trim((string) $read('FF_PAYMENT_MODE', ['paystack', 'mode'], 'disabled')));
    if (!in_array($paymentMode, ['disabled', 'test', 'live'], true)) {
        throw new RuntimeException('FF_PAYMENT_MODE must be disabled, test, or live.');
    }
    $paystack = [
        'enabled' => ff_config_bool($read('FF_PAYSTACK_ENABLED', ['paystack', 'enabled'], false)),
        'mode' => $paymentMode,
        'test_public_key' => trim((string) $read('FF_PAYSTACK_TEST_PUBLIC_KEY', ['paystack', 'test_public_key'], '')),
        'test_secret_key' => trim((string) $read('FF_PAYSTACK_TEST_SECRET_KEY', ['paystack', 'test_secret_key'], '')),
        'test_webhook_secret' => trim((string) $read('FF_PAYSTACK_TEST_WEBHOOK_SECRET', ['paystack', 'test_webhook_secret'], '')),
        'live_public_key' => trim((string) $read('FF_PAYSTACK_LIVE_PUBLIC_KEY', ['paystack', 'live_public_key'], '')),
        'live_secret_key' => trim((string) $read('FF_PAYSTACK_LIVE_SECRET_KEY', ['paystack', 'live_secret_key'], '')),
    ];
    if (!$production && ($paystack['live_public_key'] !== '' || $paystack['live_secret_key'] !== '')) {
        throw new RuntimeException('Live Paystack credentials are not permitted outside production.');
    }
    if ($production && ($paystack['test_public_key'] !== '' || $paystack['test_secret_key'] !== '' || $paystack['test_webhook_secret'] !== '')) {
        throw new RuntimeException('Test Paystack credentials are not permitted in production.');
    }
    if ($paystack['enabled']) {
        $expectedMode = $production ? 'live' : 'test';
        if ($paymentMode !== $expectedMode) {
            throw new RuntimeException('Paystack mode does not match the application environment.');
        }
        $publicKey = $production ? $paystack['live_public_key'] : $paystack['test_public_key'];
        $secretKey = $production ? $paystack['live_secret_key'] : $paystack['test_secret_key'];
        $prefix = $production ? 'live' : 'test';
        if ($publicKey === '' || $secretKey === '') {
            throw new RuntimeException('Paystack is enabled but its selected credentials are incomplete.');
        }
        if (!str_starts_with($publicKey, 'pk_' . $prefix . '_') || !str_starts_with($secretKey, 'sk_' . $prefix . '_')) {
            throw new RuntimeException('Paystack credential types do not match the selected mode.');
        }
    } elseif ($paymentMode !== 'disabled') {
        throw new RuntimeException('Set payment mode to disabled until Paystack is enabled for its implementation phase.');
    }

    $brevo = [
        'enabled' => ff_config_bool($read('FF_BREVO_ENABLED', ['brevo', 'enabled'], false)),
        'api_key' => trim((string) $read('FF_BREVO_API_KEY', ['brevo', 'api_key'], '')),
        'sender_email' => trim((string) $read('FF_BREVO_SENDER_EMAIL', ['brevo', 'sender_email'], '')),
        'sender_name' => trim((string) $read('FF_BREVO_SENDER_NAME', ['brevo', 'sender_name'], '')),
    ];
    if ($brevo['enabled'] && ($brevo['api_key'] === '' || filter_var($brevo['sender_email'], FILTER_VALIDATE_EMAIL) === false || $brevo['sender_name'] === '')) {
        throw new RuntimeException('Brevo is enabled but its API key or sender settings are incomplete.');
    }

    $whatsapp = [
        'enabled' => ff_config_bool($read('FF_WHATSAPP_ENABLED', ['whatsapp', 'enabled'], false)),
        'access_token' => trim((string) $read('FF_WHATSAPP_ACCESS_TOKEN', ['whatsapp', 'access_token'], '')),
        'phone_number_id' => trim((string) $read('FF_WHATSAPP_PHONE_NUMBER_ID', ['whatsapp', 'phone_number_id'], '')),
        'business_account_id' => trim((string) $read('FF_WHATSAPP_BUSINESS_ACCOUNT_ID', ['whatsapp', 'business_account_id'], '')),
        'webhook_verify_token' => trim((string) $read('FF_WHATSAPP_WEBHOOK_VERIFY_TOKEN', ['whatsapp', 'webhook_verify_token'], '')),
        'api_version' => trim((string) $read('FF_WHATSAPP_API_VERSION', ['whatsapp', 'api_version'], '')),
    ];
    if ($whatsapp['enabled'] && (in_array('', [$whatsapp['access_token'], $whatsapp['phone_number_id'], $whatsapp['business_account_id'], $whatsapp['webhook_verify_token'], $whatsapp['api_version']], true) || preg_match('/^v\d+\.\d+$/', $whatsapp['api_version']) !== 1)) {
        throw new RuntimeException('WhatsApp is enabled but its API settings are incomplete or invalid.');
    }

    $webhookBaseUrl = trim((string) $read('FF_WEBHOOK_BASE_URL', ['webhook', 'base_url'], ''));
    $webhooksEnabled = ff_config_bool($read('FF_WEBHOOKS_ENABLED', ['webhook', 'enabled'], false));
    $webhookTestMode = ff_config_bool($read('FF_WEBHOOK_TEST_MODE', ['webhook', 'test_mode'], !$production), !$production);
    if ($webhooksEnabled) {
        if ($webhookBaseUrl === '' || filter_var($webhookBaseUrl, FILTER_VALIDATE_URL) === false || strtolower((string) parse_url($webhookBaseUrl, PHP_URL_SCHEME)) !== 'https') {
            throw new RuntimeException('Enabled webhooks require a valid HTTPS callback base URL.');
        }
        if ($production === $webhookTestMode) {
            throw new RuntimeException('Webhook test mode must match the application environment.');
        }
    }

    $activePaymentCredentials = $paymentMode === 'test'
        ? ['public_key' => $paystack['test_public_key'], 'secret_key' => $paystack['test_secret_key']]
        : ($paymentMode === 'live'
            ? ['public_key' => $paystack['live_public_key'], 'secret_key' => $paystack['live_secret_key']]
            : ['public_key' => '', 'secret_key' => '']);

    return [
        'app' => [
            'environment' => $environmentName,
            'debug' => $debug,
            'base_url' => $baseUrl,
            'name' => trim((string) $read('FF_APP_NAME', ['app', 'name'], 'Fragrance Flair')),
        ],
        'database' => $database,
        'paystack' => $paystack + ['active' => $activePaymentCredentials],
        'brevo' => $brevo,
        'whatsapp' => $whatsapp,
        'webhook' => [
            'enabled' => $webhooksEnabled,
            'base_url' => $webhookBaseUrl,
            'test_mode' => $webhookTestMode,
        ],
    ];
}

function ff_config(): array
{
    static $config = null;
    if ($config === null) {
        $config = ff_build_config();
    }
    return $config;
}

/** Return only values safe for an intentional public status response. */
function ff_public_config(?array $config = null): array
{
    $config ??= ff_config();
    return [
        'app_name' => $config['app']['name'],
        'environment' => $config['app']['environment'],
        'base_url' => $config['app']['base_url'],
        'debug' => $config['app']['debug'],
        'payment_mode' => $config['paystack']['mode'],
        'payments_simulated' => $config['app']['environment'] !== 'production',
    ];
}
