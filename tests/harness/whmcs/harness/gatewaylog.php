<?php

/**
 * TEST HARNESS, NOT WHMCS: like Billing > Gateway Log and Billing > Transactions in the WHMCS admin area. Values
 * that look like CoolPay keys or callback secrets are masked.
 */

use WHMCS\Database\Capsule;

require dirname(__DIR__) . '/init.php';
require_once ROOTDIR . '/includes/page.php';

$invoiceFilter = isset($_GET['invoice']) ? (int) $_GET['invoice'] : 0;
$log = Capsule::table('tblgatewaylog')->orderBy('id', 'desc')->limit(40)->get();
if ($invoiceFilter > 0) {
    $log = $log->filter(static function ($row) use ($invoiceFilter) {
        return preg_match('/^invoice_id => ' . $invoiceFilter . '$/m', (string) $row->data) === 1;
    });
}
$accounts = Capsule::table('tblaccounts')->orderBy('id', 'desc')->limit(20)->get();
if ($invoiceFilter > 0) {
    $accounts = $accounts->where('invoiceid', $invoiceFilter);
}
harness_head('Gateway Log');
?>
<div class="panel">
  <h1>Transaksi<?= $invoiceFilter > 0 ? ' invoice #' . h($invoiceFilter) : '' ?></h1>
  <p class="muted small">tblaccounts: pembayaran yang dicatat addInvoicePayment()</p>
  <table id="accounts">
    <thead><tr><th>Tanggal</th><th>Invoice</th><th>Gateway</th><th>ID transaksi</th><th class="num">Masuk</th><th class="num">Biaya</th></tr></thead>
    <tbody>
      <?php foreach ($accounts as $tx) : ?>
        <tr><td><?= h($tx->date) ?></td><td>#<?= h($tx->invoiceid) ?></td><td><?= h($tx->gateway) ?></td><td><?= h(harness_mask($tx->transid)) ?></td><td class="num"><?= h(harness_rupiah($tx->amountin)) ?></td><td class="num"><?= h(harness_rupiah($tx->fees)) ?></td></tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<div class="panel">
  <h1>Gateway Log</h1>
  <p class="muted small">tblgatewaylog: semua callback, termasuk yang ditolak</p>
  <table id="gatewaylog">
    <thead><tr><th style="width:110px">Tanggal</th><th style="width:84px">Gateway</th><th>Data</th><th style="width:150px">Hasil</th></tr></thead>
    <tbody>
      <?php foreach ($log as $row) : ?>
        <tr><td><?= h($row->date) ?></td><td><?= h($row->gateway) ?></td><td><pre><?= h(harness_mask($row->data)) ?></pre></td><td><strong><?= h($row->result) ?></strong></td></tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php
harness_foot();
