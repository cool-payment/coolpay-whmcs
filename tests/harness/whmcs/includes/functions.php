<?php

/**
 * TEST HARNESS, NOT WHMCS: always-loaded WHMCS functions (localAPI, logActivity, logModuleCall).
 */

use WHMCS\Database\Capsule;

/**
 * localAPI($command, $postData, $adminUser = ''): only the commands the module uses, with WHMCS's answer shape.
 *
 * @return array<string, mixed>
 */
function localAPI($command, $postData = [], $adminUser = '')
{
    if (strtolower($command) !== 'getinvoice') {
        return ['result' => 'error', 'message' => 'Harness: command not implemented: ' . $command];
    }
    $id = (int) ($postData['invoiceid'] ?? 0);
    $invoice = Capsule::table('tblinvoices')->where('id', $id)->first();
    if ($invoice === null) {
        return ['result' => 'error', 'message' => 'Invoice ID Not Found'];
    }
    $items = [];
    foreach (Capsule::table('tblinvoiceitems')->where('invoiceid', $id)->orderBy('id')->get() as $item) {
        $items[] = [
            'id' => (int) $item->id,
            'type' => (string) $item->type,
            'relid' => (int) $item->relid,
            'description' => (string) $item->description,
            'amount' => number_format((float) $item->amount, 2, '.', ''),
            'taxed' => (int) $item->taxed,
        ];
    }
    // As WHMCS: tblinvoices.total is already net of applied credit (updateInvoiceTotal), so balance = total - paid.
    $paid = (float) Capsule::table('tblaccounts')->where('invoiceid', $id)->sum('amountin')
        - (float) Capsule::table('tblaccounts')->where('invoiceid', $id)->sum('amountout');
    $transactions = [];
    foreach (Capsule::table('tblaccounts')->where('invoiceid', $id)->orderBy('id')->get() as $tx) {
        $transactions[] = (array) $tx;
    }

    return [
        'result' => 'success',
        'invoiceid' => (int) $invoice->id,
        'invoicenum' => (string) $invoice->invoicenum,
        'userid' => (int) $invoice->userid,
        'date' => (string) $invoice->date,
        'duedate' => (string) $invoice->duedate,
        'datepaid' => (string) $invoice->datepaid,
        'subtotal' => number_format((float) $invoice->subtotal, 2, '.', ''),
        'credit' => number_format((float) $invoice->credit, 2, '.', ''),
        'tax' => number_format((float) $invoice->tax, 2, '.', ''),
        'tax2' => number_format((float) $invoice->tax2, 2, '.', ''),
        'total' => number_format((float) $invoice->total, 2, '.', ''),
        'balance' => number_format(max(0, (float) $invoice->total - $paid), 2, '.', ''),
        'status' => (string) $invoice->status,
        'paymentmethod' => (string) $invoice->paymentmethod,
        'notes' => (string) $invoice->notes,
        'items' => ['item' => $items],
        'transactions' => $transactions === [] ? '' : ['transaction' => $transactions],
    ];
}

/**
 * logActivity($description, $userId = 0): a line in the Activity Log (tblactivitylog).
 */
function logActivity($description, $userId = 0)
{
    Capsule::table('tblactivitylog')->insert([
        'date' => date('Y-m-d H:i:s'),
        'description' => (string) $description,
        'user' => 'System',
        'userid' => (int) $userId,
        'ipaddr' => isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '',
    ]);
}

/**
 * logModuleCall($module, $action, $requestString, $responseData, $processedData, $replaceVars): a Module Log
 * entry; every value in $replaceVars is replaced with asterisks before it is stored, like WHMCS does.
 */
function logModuleCall($module, $action, $requestString, $responseData, $processedData = '', $replaceVars = [])
{
    $text = static function ($value) use ($replaceVars) {
        $value = is_array($value) || is_object($value) ? print_r($value, true) : (string) $value;
        foreach ((array) $replaceVars as $secret) {
            if (is_string($secret) && $secret !== '') {
                $value = str_replace($secret, str_repeat('*', strlen($secret)), $value);
            }
        }

        return $value;
    };
    Capsule::table('tblmodulelog')->insert([
        'date' => date('Y-m-d H:i:s'),
        'module' => (string) $module,
        'action' => (string) $action,
        'request' => $text($requestString),
        'response' => $text($responseData),
        'arrdata' => $text($processedData),
    ]);
}
