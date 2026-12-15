<?php

/**
 * TEST HARNESS, NOT WHMCS: shared page helpers for the harness pages.
 */

function h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function harness_rupiah($amount)
{
    return 'Rp ' . number_format((float) $amount, 0, ',', '.');
}

/** Masks anything that looks like a CoolPay key or callback secret. */
function harness_mask($text)
{
    return preg_replace_callback('/cp_(test|live)_(sk|whsec)_[A-Za-z0-9_-]+/', static function ($m) {
        return 'cp_' . $m[1] . '_' . $m[2] . '_****' . substr($m[0], -4);
    }, (string) $text);
}

function harness_head($title)
{
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . h($title) . '</title><style>';
    echo <<<'CSS'
:root { --ink:#1f2933; --muted:#616e7c; --line:#e4e7eb; --bg:#f5f7fa; --brand:#1a5f7a; --ok:#1e7d4f; --warn:#b7791f; }
* { box-sizing: border-box; }
body { margin:0; font:15px/1.5 "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; color:var(--ink); background:var(--bg); }
.topbar { background:#22303c; color:#fff; }
.topbar .wrap { display:flex; align-items:center; justify-content:space-between; height:56px; }
.topbar a { color:#fff; text-decoration:none; font-weight:600; }
.topbar .tag { font-size:12px; color:#cbd2d9; }
.wrap { max-width:1060px; margin:0 auto; padding:0 24px; }
.panel { background:#fff; border:1px solid var(--line); border-radius:6px; padding:28px 32px; margin:24px 0; }
.row { display:flex; gap:24px; justify-content:space-between; flex-wrap:wrap; }
h1 { font-size:24px; margin:0; }
h2 { font-size:15px; margin:0 0 8px; color:var(--muted); text-transform:uppercase; letter-spacing:.04em; }
.badge { display:inline-block; padding:4px 12px; border-radius:4px; font-weight:700; font-size:14px; text-transform:uppercase; }
.badge.unpaid { background:#fdecec; color:#c53030; }
.badge.paid { background:#e3f5ea; color:var(--ok); }
.badge.other { background:#eef1f4; color:var(--muted); }
table { width:100%; border-collapse:collapse; margin-top:8px; }
th, td { text-align:left; padding:9px 10px; border-bottom:1px solid var(--line); vertical-align:top; }
th { background:#f0f3f6; font-size:13px; color:var(--muted); }
td.num, th.num { text-align:right; white-space:nowrap; }
tfoot td { font-weight:600; }
.muted { color:var(--muted); }
.alert { padding:12px 16px; border-radius:4px; margin:16px 0 0; }
.alert-success { background:#e3f5ea; color:#14532d; border:1px solid #b7e1c7; }
.alert-info { background:#e8f1fb; color:#1e3a5f; border:1px solid #bfd6f0; }
.alert-warning { background:#fff6e0; color:#7a4d00; border:1px solid #f3d8a0; }
.paybox { border:1px dashed var(--line); border-radius:6px; padding:16px 18px; text-align:center; min-width:280px; }
.btn { display:inline-block; border:0; border-radius:4px; padding:11px 26px; font-size:16px; font-weight:600; cursor:pointer; }
.btn-success { background:#28a745; color:#fff; }
.btn-success:hover { background:#218838; }
.small { font-size:13px; }
.text-muted { color:var(--muted); }
pre { margin:0; white-space:pre-wrap; font:12px/1.45 ui-monospace, "DejaVu Sans Mono", monospace; }
#gatewaylog { table-layout:fixed; }
#gatewaylog pre { font-size:11px; line-height:1.4; overflow-wrap:anywhere; }
footer { color:var(--muted); font-size:12px; padding:0 0 30px; }
CSS;
    echo '</style></head><body><div class="topbar"><div class="wrap"><a href="/harness/">Toko Uji WHMCS</a><span class="tag">Harness uji modul CoolPay, bukan WHMCS asli</span></div></div><div class="wrap">';
}

function harness_foot()
{
    echo '<footer>Halaman ini dibuat oleh harness uji coolpay-whmcs untuk meniru WHMCS. WHMCS asli tidak dijalankan.</footer></div></body></html>';
}
