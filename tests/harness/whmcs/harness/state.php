<?php

/**
 * TEST HARNESS, NOT WHMCS: JSON with the invoice row, its tblaccounts rows, and its Gateway Log entries.
 */

use WHMCS\Database\Capsule;

require dirname(__DIR__) . '/init.php';
require_once ROOTDIR . '/includes/page.php';

$id = (int) ($_GET['id'] ?? 0);
$invoice = Capsule::table('tblinvoices')->where('id', $id)->first();
$accounts = Capsule::table('tblaccounts')->where('invoiceid', $id)->orderBy('id')->get();
$log = Capsule::table('tblgatewaylog')->orderBy('id')->get()->filter(static function ($row) use ($id) {
    return preg_match('/^invoice_id => ' . $id . '$/m', (string) $row->data) === 1;
})->values();
header('Content-Type: application/json');
echo json_encode([
    'invoice' => $invoice,
    'accounts' => $accounts,
    'gatewaylog' => $log->map(static function ($row) {
        return ['date' => $row->date, 'result' => $row->result, 'data' => harness_mask($row->data)];
    }),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
