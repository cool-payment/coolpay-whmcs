<?php

/**
 * Builds the WHMCS test harness (NOT WHMCS) for a manual or end-to-end run against a CoolPay stack.
 *
 *   WHMCS_DB_ENV=/path/db.env php tests/harness/setup.php --docroot=/path/whmcs --system-url=http://localhost:8086 \
 *       --coolpay-env=/path/merchant.env [--reset]
 *
 * --coolpay-env: KEY=VALUE file with COOLPAY_SECRET_KEY and COOLPAY_CALLBACK_SECRET (and optionally COOLPAY_API_BASE,
 * COOLPAY_JS_BASE); the keys are stored as the gateway settings, like an admin saving them in WHMCS.
 * --reset: empties the harness tables first (invoice IDs continue from a time-based number, so merchant_ref values
 * never repeat at CoolPay).
 */

declare(strict_types=1);

use CoolPay\Whmcs\Tests\Support\Harness;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$options = getopt('', ['docroot:', 'system-url:', 'coolpay-env:', 'reset']);
foreach (['docroot', 'system-url', 'coolpay-env'] as $required) {
    if (!isset($options[$required]) || !is_string($options[$required])) {
        fwrite(STDERR, "Missing --{$required}\n");
        exit(2);
    }
}
$db = Harness::dbFromEnv();
if ($db === null) {
    fwrite(STDERR, "Set WHMCS_DB_ENV or WHMCS_DB_* for the harness database.\n");
    exit(2);
}
$coolpay = Harness::readEnvFile($options['coolpay-env']);
foreach (['COOLPAY_SECRET_KEY', 'COOLPAY_CALLBACK_SECRET'] as $key) {
    if (($coolpay[$key] ?? '') === '') {
        fwrite(STDERR, "{$key} missing in --coolpay-env\n");
        exit(2);
    }
}

$docroot = rtrim($options['docroot'], '/');
Harness::build($docroot, $db, ['api_base' => $coolpay['COOLPAY_API_BASE'] ?? '', 'js_base' => $coolpay['COOLPAY_JS_BASE'] ?? '']);
require $docroot . '/init.php';
Harness::schema();
if (isset($options['reset'])) {
    Harness::reset($options['system-url'], 1000 + (int) (time() % 8000000));
} else {
    Harness::seed($options['system-url']);
    \WHMCS\Config\Setting::setValue('SystemURL', rtrim($options['system-url'], '/') . '/');
}
Harness::configureGateway([
    'testMode' => 'on',
    'sandboxSecretKey' => $coolpay['COOLPAY_SECRET_KEY'],
    'sandboxCallbackSecret' => $coolpay['COOLPAY_CALLBACK_SECRET'],
    'liveSecretKey' => $coolpay['COOLPAY_LIVE_SECRET_KEY'] ?? '',
    'liveCallbackSecret' => $coolpay['COOLPAY_LIVE_CALLBACK_SECRET'] ?? '',
    'allowedMethods' => '',
    'sessionLifetime' => '86400',
    'merchantRefPrefix' => 'INV-',
    'debugLog' => 'on',
]);
echo "harness ready: {$docroot} (system URL " . rtrim($options['system-url'], '/') . "/)\n";
