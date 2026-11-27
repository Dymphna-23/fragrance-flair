<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/brevo_sandbox.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
};
$valid = ['enabled' => true, 'api_key' => 'synthetic-api-key-never-used', 'sender_email' => 'fragranceflair88@gmail.com', 'sender_name' => 'Fragrance Flair'];
$called = false;
$mock = static function (string $url, array $headers, string $body, int $timeout) use (&$called): array {
    $called = true;
    $decoded = json_decode($body, true);
    if ($url !== 'https://api.brevo.com/v3/smtp/email' || $timeout !== 15) throw new RuntimeException('Unexpected transport arguments.');
    if (!in_array('X-Sib-Sandbox: drop', $headers, true) || ($decoded['headers']['X-Sib-Sandbox'] ?? null) !== 'drop') throw new RuntimeException('Sandbox marker was missing.');
    if (($decoded['to'][0]['email'] ?? '') !== FF_BREVO_SANDBOX_DIAGNOSTIC_RECIPIENT) throw new RuntimeException('Diagnostic recipient was not used.');
    if (!str_contains($decoded['to'][0]['email'], '.invalid')) throw new RuntimeException('Recipient must be non-deliverable.');
    if (str_contains($body, 'synthetic-api-key-never-used') || !in_array('api-key: synthetic-api-key-never-used', $headers, true)) throw new RuntimeException('The API key must be sent only as the provider auth header.');
    return ['status' => 201, 'body' => '{"messageId":"<sandbox-mock-id>"}', 'error' => ''];
};
$headerChecks = 0;
$providerResponse = static function (int $status, string $body = '', string $error = '') use (&$headerChecks): callable {
    return static function (string $url, array $headers, string $requestBody, int $timeout) use ($status, $body, $error, &$headerChecks): array {
        $decoded = json_decode($requestBody, true);
        if (!in_array('X-Sib-Sandbox: drop', $headers, true) || ($decoded['headers']['X-Sib-Sandbox'] ?? null) !== 'drop') throw new RuntimeException('A sandbox request was missing its sandbox marker.');
        $headerChecks++;
        return ['status' => $status, 'body' => $body, 'error' => $error];
    };
};

$missingKey = brevo_sandbox_diagnostic(array_replace($valid, ['api_key' => '']), static function () use (&$called): array { $called = true; return []; });
$assert($missingKey['state'] === 'configuration_error' && !$called, 'Missing API key is rejected before transport.');
$disabled = brevo_sandbox_diagnostic(array_replace($valid, ['enabled' => false]), static function () use (&$called): array { $called = true; return []; });
$assert($disabled['state'] === 'configuration_error' && !$called, 'Brevo disabled is rejected before transport.');
$missingSender = brevo_sandbox_diagnostic(['enabled' => true, 'api_key' => 'mock', 'sender_email' => '', 'sender_name' => 'Fragrance Flair'], static function () use (&$called): array { $called = true; return []; });
$assert($missingSender['state'] === 'configuration_error' && !$called, 'Missing sender configuration is rejected before transport.');
$invalidSender = brevo_sandbox_diagnostic(['enabled' => true, 'api_key' => 'mock', 'sender_email' => 'not-an-email', 'sender_name' => 'Fragrance Flair'], static function () use (&$called): array { $called = true; return []; });
$assert($invalidSender['state'] === 'configuration_error' && !$called, 'Invalid sender address is rejected before transport.');
$missingName = brevo_sandbox_diagnostic(['enabled' => true, 'api_key' => 'mock', 'sender_email' => 'sender@example.test', 'sender_name' => ''], static function () use (&$called): array { $called = true; return []; });
$assert($missingName['state'] === 'configuration_error' && !$called, 'Missing sender name is rejected before transport.');
$accepted = brevo_sandbox_diagnostic($valid, $mock);
$assert($accepted['state'] === 'sandbox_accepted' && str_contains($accepted['reason'], 'No email was sent or delivered'), 'Successful sandbox response is accurately described as no delivery.');
$assert($called, 'The mocked transport was invoked for valid enabled configuration.');
$authFailure = brevo_sandbox_diagnostic($valid, $providerResponse(401, '{"message":"private response"}'));
$assert($authFailure['state'] === 'authentication_failure' && !str_contains($authFailure['reason'], 'private response'), 'Authentication failure is categorized without provider response data.');
$forbidden = brevo_sandbox_diagnostic($valid, $providerResponse(403));
$assert($forbidden['state'] === 'authentication_failure', 'HTTP 403 is categorized as an authentication/permission failure.');
$rejected = brevo_sandbox_diagnostic($valid, $providerResponse(400, '{"message":"private body"}'));
$assert($rejected['state'] === 'provider_rejected' && str_contains($rejected['reason'], 'HTTP 400') && !str_contains($rejected['reason'], 'private body'), 'Provider rejection shows only a safe status.');
$timeout = brevo_sandbox_diagnostic($valid, $providerResponse(0, '', 'timeout'));
$assert($timeout['state'] === 'timeout', 'Timeout is reported distinctly.');
$connection = brevo_sandbox_diagnostic($valid, $providerResponse(0, '', 'connection'));
$assert($connection['state'] === 'connection_error', 'Connection errors are categorized.');
$invalid = brevo_sandbox_diagnostic($valid, $providerResponse(201, 'not-json'));
$assert($invalid['state'] === 'invalid_response', 'Malformed provider response is reported safely.');
$missingId = brevo_sandbox_diagnostic($valid, $providerResponse(201, '{"ok":true}'));
$assert($missingId['state'] === 'invalid_response', 'A 201 without the expected provider message ID is rejected.');
$assert($headerChecks === 7, 'Every mocked HTTP attempt includes the sandbox marker in both HTTP and API payload headers.');
$assert(brevo_sandbox_is_cli('cli') && !brevo_sandbox_is_cli('cli-server') && !brevo_sandbox_is_cli('fpm-fcgi'), 'Only CLI SAPI is allowed.');

$script = file_get_contents(__DIR__ . '/../scripts/brevo_sandbox_diagnostic.php');
$assert(is_string($script) && str_contains($script, 'brevo_sandbox_is_cli(PHP_SAPI)') && strpos($script, 'brevo_sandbox_is_cli(PHP_SAPI)') < strpos($script, 'ff_config()'), 'CLI execution is checked before configuration loading.');
$assert(is_string($script) && !str_contains($script, 'database.php') && !str_contains($script, 'bootstrap.php') && !str_contains($script, 'db()'), 'Diagnostic script has no database connection or write path.');
$helper = file_get_contents(__DIR__ . '/../includes/brevo_sandbox.php');
$assert(is_string($helper) && !str_contains($helper, 'db()') && !str_contains($helper, 'PDO'), 'Sandbox helper performs no database operations.');
$assert(is_string($script) && !str_contains($script, 'CURLOPT_VERBOSE') && !str_contains($script, 'var_dump'), 'Diagnostic does not enable verbose request logging or dump secrets.');

fwrite(STDOUT, "Brevo sandbox diagnostic checks passed: {$checks}. All provider calls were mocked; no email was sent.\n");
