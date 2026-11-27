<?php
/** CLI-only Brevo API validation. Sandbox requests never send email and never touch the CRM database. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/brevo_sandbox.php';

if (!brevo_sandbox_is_cli(PHP_SAPI)) {
    http_response_code(404);
    exit("Not found. Run this diagnostic from the command line.\n");
}

require_once __DIR__ . '/../config/app.php';
try {
    $configuration = ff_config();
} catch (Throwable) {
    fwrite(STDERR, "Configuration error. Check the private local settings; no request was made.\n");
    exit(2);
}

$result = brevo_sandbox_diagnostic($configuration['brevo']);
fwrite($result['state'] === 'sandbox_accepted' ? STDOUT : STDERR, $result['reason'] . "\n");
exit($result['state'] === 'sandbox_accepted' ? 0 : 1);
