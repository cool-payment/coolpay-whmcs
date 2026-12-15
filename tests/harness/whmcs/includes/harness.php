<?php

/**
 * TEST HARNESS, NOT WHMCS: configuration, Capsule, App, WHMCS\Config\Setting, and the always-loaded functions.
 */

if (defined('COOLPAY_HARNESS_LOADED')) {
    return;
}
define('COOLPAY_HARNESS_LOADED', true);

// WHMCS's configuration.php: $db_host, $db_port, $db_username, $db_password, $db_name (plus harness extras).
$db_host = $db_port = $db_username = $db_password = $db_name = '';
$harness_autoload = '';
require ROOTDIR . '/configuration.php';
require_once $harness_autoload;

require_once __DIR__ . '/classes.php';

$capsule = new \WHMCS\Database\Capsule();
$capsule->addConnection([
    'driver' => 'mysql',
    'host' => $db_host,
    'port' => (int) ($db_port !== '' ? $db_port : 3306),
    'database' => $db_name,
    'username' => $db_username,
    'password' => $db_password,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => false,
]);
$capsule->setAsGlobal();
unset($db_password);

require_once ROOTDIR . '/includes/functions.php';
