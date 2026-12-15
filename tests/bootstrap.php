<?php

declare(strict_types=1);

use CoolPay\Whmcs\Tests\Support\Harness;

require dirname(__DIR__) . '/vendor/autoload.php';

// The harness needs MariaDB or MySQL, like WHMCS. Use a database that only the tests use: every test empties it.
$values = [];
$file = getenv('WHMCS_DB_ENV');
if (is_string($file) && $file !== '' && is_file($file)) {
    $values = Harness::readEnvFile($file);
}
$testName = getenv('WHMCS_DB_TEST_NAME');
$testName = is_string($testName) && $testName !== '' ? $testName : ($values['DB_TEST_DATABASE'] ?? null);
// With an env file, only its DB_TEST_DATABASE is used, never its DB_DATABASE (that one may hold a harness you use).
$db = $values !== [] && $testName === null ? null : Harness::dbFromEnv($testName);
if ($db === null) {
    fwrite(STDERR, "Set WHMCS_DB_ENV (a KEY=VALUE file with DB_HOST, DB_PORT, DB_TEST_DATABASE, DB_USERNAME, DB_PASSWORD)\n"
        . "or WHMCS_DB_HOST, WHMCS_DB_PORT, WHMCS_DB_NAME, WHMCS_DB_USER, WHMCS_DB_PASSWORD for a test database.\n");
    exit(1);
}

$docroot = dirname(__DIR__) . '/build/whmcs-test';
Harness::build($docroot, $db);
define('COOLPAY_WHMCS_TEST_DOCROOT', $docroot);

require $docroot . '/init.php';
App::load_function('gateway');
App::load_function('invoice');
Harness::schema();
require_once $docroot . '/modules/gateways/coolpay.php';
