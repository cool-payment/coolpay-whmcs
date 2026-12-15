<?php

/**
 * TEST HARNESS, NOT WHMCS: POST creates a new unpaid invoice "Hosting Paket Rumahan 12 bulan" (Rp 300.000) for
 * the demo client, paid with CoolPay, and redirects to it.
 */

use CoolPay\Whmcs\Tests\Support\Harness;

require dirname(__DIR__) . '/init.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    exit('POST only');
}
$amount = isset($_POST['amount']) && preg_match('/^\d{1,12}(\.\d{1,2})?$/', (string) $_POST['amount']) === 1 ? (string) $_POST['amount'] : '300000.00';
$id = Harness::createInvoice([['Hosting Paket Rumahan 12 bulan', $amount]]);
header('Location: /viewinvoice.php?id=' . $id, true, 303);
