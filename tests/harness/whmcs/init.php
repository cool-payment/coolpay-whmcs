<?php

/**
 * TEST HARNESS, NOT WHMCS. Stands in for WHMCS's init.php: defines WHMCS, connects WHMCS\Database\Capsule, and
 * loads the global functions that a gateway module and its callback use, with WHMCS's documented signatures.
 */

if (!defined('WHMCS')) {
    define('WHMCS', true);
}
if (!defined('ROOTDIR')) {
    define('ROOTDIR', __DIR__);
}

require_once ROOTDIR . '/includes/harness.php';
