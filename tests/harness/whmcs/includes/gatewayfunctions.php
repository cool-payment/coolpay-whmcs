<?php

/**
 * TEST HARNESS, NOT WHMCS: the gateway functions from WHMCS's includes/gatewayfunctions.php, following the
 * documented behaviour (https://developers.whmcs.com/payment-gateways/callbacks/).
 */

use WHMCS\Database\Capsule;

/**
 * Configuration values of a gateway module (tblpaymentgateways) plus 'paymentmethod'. An inactive module has no
 * settings, so 'type' is missing. With an invoice ID, the invoice, client, and system parameters that WHMCS
 * passes to the _link function are added.
 *
 * @return array<string, mixed>
 */
function getGatewayVariables($gateway, $invoiceid = '')
{
    $params = [];
    foreach (Capsule::table('tblpaymentgateways')->where('gateway', $gateway)->orderBy('id')->get() as $row) {
        $params[$row->setting] = $row->value;
    }
    $params['paymentmethod'] = $gateway;
    if ($invoiceid === '' || $invoiceid === null) {
        return $params;
    }

    $invoice = Capsule::table('tblinvoices')->where('id', (int) $invoiceid)->first();
    if ($invoice === null) {
        return $params;
    }
    $client = Capsule::table('tblclients')->where('id', $invoice->userid)->first();
    $currency = Capsule::table('tblcurrencies')->where('id', $client !== null ? $client->currency : 0)->first()
        ?: Capsule::table('tblcurrencies')->where('default', 1)->first();
    // As WHMCS: tblinvoices.total is already net of applied credit (updateInvoiceTotal), so balance = total - paid.
    $paid = (float) Capsule::table('tblaccounts')->where('invoiceid', $invoice->id)->sum('amountin')
        - (float) Capsule::table('tblaccounts')->where('invoiceid', $invoice->id)->sum('amountout');
    $balance = max(0, (float) $invoice->total - $paid);
    $systemUrl = rtrim((string) \WHMCS\Config\Setting::getValue('SystemURL'), '/') . '/';
    $companyName = (string) \WHMCS\Config\Setting::getValue('CompanyName');
    $number = (string) $invoice->invoicenum !== '' ? (string) $invoice->invoicenum : (string) $invoice->id;

    $params['invoiceid'] = (int) $invoice->id;
    $params['invoicenum'] = (string) $invoice->invoicenum;
    $params['description'] = $companyName . ' - Invoice #' . $number;
    $params['amount'] = number_format($balance, 2, '.', '');
    $params['currency'] = $currency !== null ? (string) $currency->code : '';
    $params['currencyId'] = $currency !== null ? (int) $currency->id : 0;
    $params['dueDate'] = (string) $invoice->duedate;
    $params['clientdetails'] = $client === null ? [] : [
        'id' => (int) $client->id,
        'userid' => (int) $client->id,
        'firstname' => (string) $client->firstname,
        'lastname' => (string) $client->lastname,
        'fullname' => trim($client->firstname . ' ' . $client->lastname),
        'companyname' => (string) $client->companyname,
        'email' => (string) $client->email,
        'address1' => (string) $client->address1,
        'address2' => (string) $client->address2,
        'city' => (string) $client->city,
        'state' => (string) $client->state,
        'postcode' => (string) $client->postcode,
        'country' => (string) $client->country,
        'phonenumber' => (string) $client->phonenumber,
        'phonenumberformatted' => $client->phonenumber !== '' ? '+62.' . ltrim(preg_replace('/\D/', '', (string) $client->phonenumber), '0') : '',
        'language' => (string) $client->language,
        'currency' => (int) $client->currency,
    ];
    $params['companyname'] = $companyName;
    $params['systemurl'] = $systemUrl;
    $params['returnurl'] = $systemUrl . 'viewinvoice.php?id=' . (int) $invoice->id;
    $params['langpaynow'] = 'Bayar Sekarang';
    $params['whmcsVersion'] = '8.13.1-release.1';

    return $params;
}

/**
 * Checks that the invoice exists (in any status) and returns its ID; otherwise logs "Invoice ID Not Found" and
 * halts the script.
 */
function checkCbInvoiceID($invoiceId, $gatewayName = 'Unknown')
{
    $id = Capsule::table('tblinvoices')->where('id', (int) $invoiceId)->value('id');
    if (!$id) {
        logTransaction($gatewayName, $_REQUEST, 'Invoice ID Not Found');
        exit;
    }

    return (int) $id;
}

/**
 * Halts the script when a transaction with this ID is already recorded (tblaccounts.transid).
 */
function checkCbTransID($transactionId)
{
    if (Capsule::table('tblaccounts')->where('transid', (string) $transactionId)->exists()) {
        exit;
    }
}

/**
 * Adds a Gateway Log entry (tblgatewaylog). Array data is stored as "key => value" lines.
 */
function logTransaction($gatewayName, $debugData, $transactionStatus)
{
    if (is_array($debugData)) {
        $lines = '';
        foreach ($debugData as $key => $value) {
            $lines .= $key . ' => ' . (is_scalar($value) || $value === null ? (string) $value : print_r($value, true)) . "\n";
        }
        $debugData = $lines;
    }
    Capsule::table('tblgatewaylog')->insert([
        'date' => date('Y-m-d H:i:s'),
        'gateway' => (string) $gatewayName,
        'data' => (string) $debugData,
        'result' => (string) $transactionStatus,
    ]);
}
