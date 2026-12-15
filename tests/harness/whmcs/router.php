<?php

/**
 * TEST HARNESS, NOT WHMCS: router for `php -S`. Like a hardened WHMCS web server, it refuses includes/,
 * configuration.php, and the module's internal files; everything else is served as files.
 */

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (preg_match('#^/(includes(/|$)|configuration\.php|router\.php|modules/gateways/coolpay/)#', $path) === 1) {
    http_response_code(403);
    echo 'Forbidden';

    return true;
}
if ($path === '/') {
    header('Location: /harness/');

    return true;
}

return false;
