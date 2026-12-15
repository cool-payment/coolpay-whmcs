<?php

/**
 * TEST HARNESS, NOT WHMCS: start page with the invoices and a button that creates a new unpaid invoice.
 */

use WHMCS\Database\Capsule;

require dirname(__DIR__) . '/init.php';
require_once ROOTDIR . '/includes/page.php';

$invoices = Capsule::table('tblinvoices')->orderBy('id', 'desc')->limit(20)->get();
harness_head('Harness WHMCS');
?>
<div class="panel">
  <h1>Invoice</h1>
  <form method="post" action="/harness/new-invoice.php" style="margin:16px 0"><button class="btn btn-success" type="submit">Buat invoice baru</button></form>
  <table>
    <thead><tr><th>Invoice</th><th>Status</th><th class="num">Total</th></tr></thead>
    <tbody>
      <?php foreach ($invoices as $invoice) : ?>
        <tr><td><a href="/viewinvoice.php?id=<?= (int) $invoice->id ?>">#<?= h($invoice->invoicenum !== '' ? $invoice->invoicenum : $invoice->id) ?></a></td><td><?= h($invoice->status) ?></td><td class="num"><?= h(harness_rupiah($invoice->total)) ?></td></tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <p><a href="/harness/gatewaylog.php">Gateway Log dan transaksi</a></p>
</div>
<?php
harness_foot();
