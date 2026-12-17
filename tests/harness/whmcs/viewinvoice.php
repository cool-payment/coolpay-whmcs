<?php

/**
 * TEST HARNESS, NOT WHMCS: a client area invoice page. Like WHMCS's viewinvoice.php it shows the invoice and, for
 * an unpaid invoice, the output of the gateway's _link function with the parameters from getGatewayVariables().
 * With paymentsuccess=true it shows the success message only when the invoice is really Paid.
 */

use WHMCS\Database\Capsule;

require __DIR__ . '/init.php';
require_once ROOTDIR . '/includes/page.php';
App::load_function('gateway');

$id = (int) ($_GET['id'] ?? 0);
$invoice = Capsule::table('tblinvoices')->where('id', $id)->first();
if ($invoice === null) {
    http_response_code(404);
    harness_head('Invoice tidak ditemukan');
    echo '<div class="panel"><h1>Invoice tidak ditemukan</h1></div>';
    harness_foot();
    exit;
}
$client = Capsule::table('tblclients')->where('id', $invoice->userid)->first();
$items = Capsule::table('tblinvoiceitems')->where('invoiceid', $id)->orderBy('id')->get();
$transactions = Capsule::table('tblaccounts')->where('invoiceid', $id)->orderBy('id')->get();
$paid = 0.0;
foreach ($transactions as $tx) {
    $paid += (float) $tx->amountin - (float) $tx->amountout;
}
// As WHMCS: tblinvoices.total is already net of applied credit, so balance = total - paid.
$balance = max(0, (float) $invoice->total - $paid);
$number = (string) $invoice->invoicenum !== '' ? (string) $invoice->invoicenum : (string) $invoice->id;
$statusLabel = ['Unpaid' => 'Belum Dibayar', 'Paid' => 'Lunas', 'Cancelled' => 'Dibatalkan', 'Payment Pending' => 'Menunggu Pembayaran'];
$statusClass = $invoice->status === 'Paid' ? 'paid' : ($invoice->status === 'Unpaid' ? 'unpaid' : 'other');

$gatewayOutput = '';
if ($invoice->status === 'Unpaid' && $invoice->paymentmethod !== '') {
    $module = preg_replace('/[^a-z0-9_]/', '', (string) $invoice->paymentmethod);
    $file = ROOTDIR . '/modules/gateways/' . $module . '.php';
    if (is_file($file)) {
        require_once $file;
        $params = getGatewayVariables($module, $id);
        if (!empty($params['type']) && function_exists($module . '_link')) {
            $gatewayOutput = call_user_func($module . '_link', $params);
        }
    }
}

harness_head('Invoice #' . $number);
?>
<div class="panel" id="invoice" data-status="<?= h($invoice->status) ?>">
  <div class="row">
    <div>
      <h1>Invoice #<?= h($number) ?></h1>
      <div class="muted">Tanggal invoice: <?= h(substr((string) $invoice->date, 0, 10)) ?> &middot; Jatuh tempo: <?= h(substr((string) $invoice->duedate, 0, 10)) ?></div>
    </div>
    <div><span id="invoice-status" class="badge <?= h($statusClass) ?>"><?= h($statusLabel[$invoice->status] ?? $invoice->status) ?></span></div>
  </div>

  <?php if (($_GET['paymentsuccess'] ?? '') === 'true') : ?>
    <?php if ($invoice->status === 'Paid') : ?>
      <div class="alert alert-success" id="payment-message">Terima kasih! Pembayaran Anda berhasil.</div>
    <?php else : ?>
      <div class="alert alert-info" id="payment-message">Terima kasih atas pembayaran Anda. Status invoice akan berubah setelah konfirmasi pembayaran kami terima.</div>
    <?php endif; ?>
  <?php endif; ?>

  <div class="row" style="margin-top:24px">
    <div>
      <h2>Ditagihkan kepada</h2>
      <div><strong><?= h($client ? trim($client->firstname . ' ' . $client->lastname) : '') ?></strong></div>
      <div class="muted"><?= h($client->companyname ?? '') ?></div>
      <div class="muted"><?= h($client->email ?? '') ?></div>
    </div>
    <div>
      <h2>Metode pembayaran</h2>
      <div><?= h($invoice->paymentmethod === 'coolpay' ? 'CoolPay' : $invoice->paymentmethod) ?></div>
      <?php if ($gatewayOutput !== '') : ?>
        <div class="paybox" style="margin-top:10px"><?= $gatewayOutput ?></div>
      <?php endif; ?>
    </div>
  </div>

  <h2 style="margin-top:28px">Rincian</h2>
  <table>
    <thead><tr><th>Deskripsi</th><th class="num">Jumlah</th></tr></thead>
    <tbody>
      <?php foreach ($items as $item) : ?>
        <tr><td><?= nl2br(h($item->description)) ?></td><td class="num"><?= h(harness_rupiah($item->amount)) ?></td></tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr><td class="num">Subtotal</td><td class="num"><?= h(harness_rupiah($invoice->subtotal)) ?></td></tr>
      <tr><td class="num">Kredit</td><td class="num"><?= h(harness_rupiah($invoice->credit)) ?></td></tr>
      <tr><td class="num">Total</td><td class="num"><?= h(harness_rupiah($invoice->total)) ?> IDR</td></tr>
    </tfoot>
  </table>

  <h2 style="margin-top:28px">Transaksi</h2>
  <table id="transactions">
    <thead><tr><th>Tanggal transaksi</th><th>Gateway</th><th>ID transaksi</th><th class="num">Jumlah</th></tr></thead>
    <tbody>
      <?php if (count($transactions) === 0) : ?>
        <tr><td colspan="4" class="muted">Belum ada transaksi</td></tr>
      <?php endif; ?>
      <?php foreach ($transactions as $tx) : ?>
        <tr><td><?= h($tx->date) ?></td><td><?= h($tx->gateway === 'coolpay' ? 'CoolPay' : $tx->gateway) ?></td><td class="transid"><?= h($tx->transid) ?></td><td class="num"><?= h(harness_rupiah($tx->amountin)) ?></td></tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td colspan="3" class="num">Sisa tagihan</td><td class="num" id="balance"><?= h(harness_rupiah($balance)) ?></td></tr></tfoot>
  </table>
</div>
<?php
harness_foot();
