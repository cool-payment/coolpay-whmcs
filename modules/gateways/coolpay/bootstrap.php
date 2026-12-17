<?php

/**
 * Loads the bundled CoolPay PHP library and the classes of this module. Safe to include more than once.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

if (!class_exists('CoolPay\\Client', false)) {
    require_once __DIR__ . '/lib/coolpay-php/init.php';
}

require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/Lang.php';
require_once __DIR__ . '/src/Gateway.php';
require_once __DIR__ . '/src/SessionStore.php';
require_once __DIR__ . '/src/StaffNotice.php';
require_once __DIR__ . '/src/CheckoutLink.php';
require_once __DIR__ . '/src/CallbackResult.php';
require_once __DIR__ . '/src/CallbackHandler.php';
