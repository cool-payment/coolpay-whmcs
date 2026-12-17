<?php

/**
 * TEST HARNESS, NOT WHMCS: addInvoicePayment() and processPaidInvoice() from WHMCS's includes/invoicefunctions.php,
 * following the documented behaviour.
 */

use WHMCS\Database\Capsule;

/**
 * Applies a payment to an invoice: a tblaccounts row (amountin, fees, transid, gateway), and the invoice becomes
 * Paid (with datepaid) once the payments cover the total. An amount of 0 or '' means the full balance.
 *
 * @return bool
 */
function addInvoicePayment($invoiceId, $transactionId, $paymentAmount, $paymentFee, $gatewayModule)
{
    // Test hook (not WHMCS): simulates an admin deleting the invoice while a callback is being applied.
    if ((string) \WHMCS\Config\Setting::getValue('HarnessDeleteInvoiceBeforePayment') === (string) (int) $invoiceId) {
        Capsule::table('tblinvoices')->where('id', (int) $invoiceId)->delete();
    }
    // Test hook (not WHMCS), fires once: "false" (WHMCS reports failure), "throw-before" (a database fault before the
    // payment row), or "throw-after" (the payment row is saved, then a hook of another module throws before the
    // invoice is marked paid).
    $failure = (string) \WHMCS\Config\Setting::getValue('HarnessAddPaymentFailure');
    if ($failure !== '') {
        \WHMCS\Config\Setting::setValue('HarnessAddPaymentFailure', '');
    }
    if ($failure === 'false') {
        return false;
    }
    if ($failure === 'throw-before') {
        throw new \RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
    }
    $invoice = Capsule::table('tblinvoices')->where('id', (int) $invoiceId)->first();
    if ($invoice === null) {
        return false;
    }
    // As WHMCS: tblinvoices.total is already net of applied credit (updateInvoiceTotal), so balance = total - paid.
    $paid = (float) Capsule::table('tblaccounts')->where('invoiceid', $invoice->id)->sum('amountin')
        - (float) Capsule::table('tblaccounts')->where('invoiceid', $invoice->id)->sum('amountout');
    $balance = max(0, (float) $invoice->total - $paid);
    $amount = ($paymentAmount === '' || (float) $paymentAmount == 0) ? $balance : (float) $paymentAmount;

    Capsule::table('tblaccounts')->insert([
        'userid' => (int) $invoice->userid,
        'currency' => 0,
        'gateway' => (string) $gatewayModule,
        'date' => date('Y-m-d H:i:s'),
        'description' => 'Invoice Payment',
        'amountin' => $amount,
        'fees' => (float) $paymentFee,
        'amountout' => 0,
        'rate' => 1,
        'transid' => (string) $transactionId,
        'invoiceid' => (int) $invoice->id,
        'refundid' => 0,
    ]);
    logActivity('Added Invoice Payment - Invoice ID: ' . (int) $invoice->id, (int) $invoice->userid);
    if ($failure === 'throw-after') {
        throw new \RuntimeException('InvoicePaid hook of another module failed');
    }

    if ($paid + $amount >= (float) $invoice->total - 0.005
        && in_array($invoice->status, ['Unpaid', 'Payment Pending'], true)) {
        processPaidInvoice((int) $invoice->id);
    }

    return true;
}

/**
 * Marks an invoice Paid (with datepaid) and runs what WHMCS runs for a paid invoice (here: an Activity Log line).
 *
 * @param int|string $invoiceId
 * @param bool|string $noEmail
 * @param string $date
 * @return void
 */
function processPaidInvoice($invoiceId, $noEmail = '', $date = '')
{
    Capsule::table('tblinvoices')->where('id', (int) $invoiceId)->update([
        'status' => 'Paid',
        'datepaid' => $date !== '' ? $date : date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
    logActivity('Invoice Marked Paid - Invoice ID: ' . (int) $invoiceId);
}
