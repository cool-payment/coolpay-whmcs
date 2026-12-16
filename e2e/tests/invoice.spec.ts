// Pays a WHMCS invoice (in the test harness, NOT WHMCS) with BCA Virtual Account through the real CoolPay popup
// and the dashboard payment simulator of a CoolPay dev or sandbox stack. The invoice becomes Paid only through the
// signed callback handled by modules/gateways/callback/coolpay.php, with the CoolPay reference as the transaction ID
// and the CoolPay fee recorded. Also checks that forged callbacks are refused.
//
// Env: COOLPAY_ENV_FILE (KEY=VALUE file with COOLPAY_SECRET_KEY, COOLPAY_API_BASE, COOLPAY_DEV_API,
// COOLPAY_DEV_ORIGIN, COOLPAY_DASHBOARD_EMAIL, COOLPAY_DASHBOARD_PASSWORD), HARNESS_URL, SCREENSHOT_DIR.
// The test never prints a secret.

import { createHmac } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, test, type APIRequestContext, type Page } from '@playwright/test';

function loadEnv(): Record<string, string> {
  const file = process.env.COOLPAY_ENV_FILE;
  if (!file) throw new Error('Set COOLPAY_ENV_FILE to the merchant env file of the dev stack.');
  const env: Record<string, string> = {};
  for (const line of readFileSync(file, 'utf8').split(/\r?\n/)) {
    const at = line.indexOf('=');
    if (at > 0) env[line.slice(0, at).trim()] = line.slice(at + 1).trim().replace(/^(['"])(.*)\1$/, '$2');
  }
  for (const name of ['COOLPAY_SECRET_KEY', 'COOLPAY_API_BASE', 'COOLPAY_DEV_API', 'COOLPAY_DEV_ORIGIN', 'COOLPAY_DASHBOARD_EMAIL', 'COOLPAY_DASHBOARD_PASSWORD']) {
    if (!env[name]) throw new Error(`${name} missing in COOLPAY_ENV_FILE`);
  }
  // This test pays bills: only with a sandbox key, and never against production.
  if (!/^cp_test_sk_/.test(env.COOLPAY_SECRET_KEY!)) throw new Error('The e2e test only runs with a sandbox key.');
  for (const url of [env.COOLPAY_API_BASE!, env.COOLPAY_DEV_ORIGIN!]) {
    const host = new URL(url).hostname;
    if ((host === 'coolpay.id' || host.endsWith('.coolpay.id')) && !host.includes('local')) throw new Error('Only a local CoolPay stack.');
  }
  return env;
}

const env = loadEnv();
const screenshotDir = process.env.SCREENSHOT_DIR ?? join('test-results', 'screenshots');
mkdirSync(screenshotDir, { recursive: true });
const shot = (page: Page, name: string) => page.screenshot({ path: join(screenshotDir, name), animations: 'disabled' });
const POPUP = 'iframe[title="Pembayaran CoolPay"]';
const CALLBACK = '/modules/gateways/callback/coolpay.php';

interface HarnessState {
  invoice: { id: number; status: string; datepaid: string | null; total: string };
  accounts: Array<{ transid: string; gateway: string; amountin: string; fees: string; invoiceid: number }>;
  gatewaylog: Array<{ result: string; data: string }>;
}

async function newInvoice(request: APIRequestContext): Promise<number> {
  const response = await request.post('/harness/new-invoice.php', { maxRedirects: 0 });
  expect(response.status()).toBe(303);
  const id = Number(/id=(\d+)/.exec(response.headers()['location'] ?? '')?.[1]);
  expect(id).toBeGreaterThan(0);
  return id;
}

async function state(request: APIRequestContext, id: number): Promise<HarnessState> {
  return (await (await request.get(`/harness/state.php?id=${id}`)).json()) as HarnessState;
}

test('pays a WHMCS invoice with BCA Virtual Account through the popup and the dashboard simulator', async ({ page, browser, request }) => {
  // 1. The unpaid invoice "Hosting Paket Rumahan 12 bulan" with the module's "Bayar sekarang" button.
  const invoiceId = await newInvoice(request);
  await page.goto(`/viewinvoice.php?id=${invoiceId}`);
  await expect(page.locator('#invoice-status')).toHaveText('Belum Dibayar');
  await expect(page.getByText('Hosting Paket Rumahan 12 bulan')).toBeVisible();
  await expect(page.locator('#invoice')).toContainText('Rp 300.000');
  const pay = page.getByRole('button', { name: 'Bayar sekarang', exact: true });
  await expect(pay).toBeVisible();
  await expect(page.locator('script[src$="/v1/coolpay.js"]')).toHaveAttribute('src', `${env.COOLPAY_DEV_ORIGIN}/v1/coolpay.js`);
  await shot(page, '01-invoice-unpaid.png');

  // 2. The popup: choose BCA Virtual Account and read the VA number.
  await pay.click();
  const popup = page.frameLocator(POPUP);
  await expect(popup.getByText('Bayar pakai apa?')).toBeVisible({ timeout: 90_000 });
  await expect(popup.getByText(`INV-${invoiceId}`)).toBeVisible();
  await popup.getByRole('button', { name: /BCA Virtual Account/ }).click();
  await expect(popup.getByText('Nomor virtual account BCA')).toBeVisible();
  const vaText = (await popup.getByText(/^\d{4}( \d{1,4})+$/).first().textContent())!.trim();
  const va = vaText.replace(/\s+/g, '');
  expect(va).toMatch(/^\d{10,20}$/);
  await shot(page, '02-popup-va.png');

  // 3. A second browser context signed in to the dashboard as this merchant pays the VA in "Simulator pembayaran".
  const dashboard = await browser.newContext({ viewport: { width: 1280, height: 800 }, locale: 'id-ID', timezoneId: 'Asia/Jakarta' });
  let reference = '';
  try {
    const signIn = await dashboard.request.post(`${env.COOLPAY_DEV_API}/api/auth/sign-in/email`, {
      headers: { origin: env.COOLPAY_DEV_ORIGIN! },
      data: { email: env.COOLPAY_DASHBOARD_EMAIL, password: env.COOLPAY_DASHBOARD_PASSWORD },
    });
    expect(signIn.status()).toBe(200);
    const admin = await dashboard.newPage();
    await admin.goto(`${env.COOLPAY_DEV_ORIGIN}/dashboard/integration/sandbox`);
    const simulator = admin.getByRole('region', { name: 'Simulator pembayaran' });
    await expect(simulator).toBeVisible({ timeout: 60_000 });
    await simulator.getByPlaceholder('Nomor VA, isi QR, atau kode e-wallet').fill(va);
    await simulator.getByRole('button', { name: 'Cari', exact: true }).click();
    await expect(simulator.getByText('Rp 300.000')).toBeVisible();
    reference = (await simulator.getByText(/^[A-Z]+-\d+$/).first().textContent())!.trim();
    await simulator.scrollIntoViewIfNeeded();
    await shot(admin, '03-dashboard-simulator.png');
    await simulator.getByRole('button', { name: 'Bayar', exact: true }).click();
    await expect(admin.getByText(`${reference} berhasil dibayar`)).toBeVisible();
  } finally {
    await dashboard.close();
  }

  // 4. The popup picks up the paid status by itself.
  await page.bringToFront();
  await expect(popup.getByText('Terima kasih, pembayaran Anda berhasil.')).toBeVisible({ timeout: 60_000 });
  await expect(popup.getByText(reference)).toBeVisible();
  await shot(page, '04-popup-paid.png');

  // 5. Back to the invoice (paymentsuccess=true). "Lunas" comes from the invoice row that the callback paid; WHMCS
  // itself does not refresh the page, so reload until the callback has been handled.
  await popup.getByRole('button', { name: /^Kembali ke / }).click();
  await expect(page.locator(POPUP)).toHaveCount(0);
  await expect(page).toHaveURL(new RegExp(`viewinvoice\\.php\\?id=${invoiceId}&paymentsuccess=true$`));
  await expect
    .poll(async () => {
      await page.reload();
      return (await page.locator('#invoice-status').textContent())?.trim();
    }, { timeout: 60_000, intervals: [1_000, 2_000, 3_000] })
    .toBe('Lunas');
  await expect(page.locator('#payment-message')).toHaveText('Terima kasih! Pembayaran Anda berhasil.');
  await expect(page.locator('#transactions .transid')).toHaveText([reference]);
  await expect(page.locator('#balance')).toHaveText('Rp 0');
  await expect(page.getByRole('button', { name: 'Bayar sekarang' })).toHaveCount(0);
  await shot(page, '05-invoice-paid.png');

  // The payment row: CoolPay reference as the transaction ID, the amount, and CoolPay's fee as the WHMCS fee.
  const paid = await state(request, invoiceId);
  expect(paid.invoice.status).toBe('Paid');
  expect(paid.invoice.datepaid).not.toBeNull();
  expect(paid.accounts).toHaveLength(1);
  expect(paid.accounts[0]).toMatchObject({ transid: reference, gateway: 'coolpay', amountin: '300000.00' });
  const transaction = (await (await fetch(`${env.COOLPAY_API_BASE}/v1/transactions/${encodeURIComponent(reference)}`, {
    headers: { authorization: `Bearer ${env.COOLPAY_SECRET_KEY}` },
  })).json()) as { status: string; fee: number; amount: number; merchant_ref: string };
  expect(transaction).toMatchObject({ status: 'PAID', amount: 300000, merchant_ref: `INV-${invoiceId}` });
  expect(transaction.fee).toBeGreaterThan(0);
  expect(Number(paid.accounts[0]!.fees)).toBe(transaction.fee);
  expect(paid.gatewaylog.map((entry) => entry.result)).toContain('Berhasil');
});

test('refuses forged callbacks and keeps the invoice unpaid', async ({ page, request }) => {
  // A fresh invoice with a real checkout session (opening the invoice page creates it).
  const invoiceId = await newInvoice(request);
  await page.goto(`/viewinvoice.php?id=${invoiceId}`);
  await expect(page.getByRole('button', { name: 'Bayar sekarang', exact: true })).toBeVisible();

  const body = JSON.stringify({
    event: 'payment.succeeded', reference: 'FAKE-0001', merchant_code: 'MRC-0000000', merchant_ref: `INV-${invoiceId}`,
    amount: 300000, fee: 0, total_paid: 300000, method: 'VA_BCA', status: 'PAID', paid_at: new Date().toISOString(), sandbox: true,
  });
  const forged = `sha256=${createHmac('sha256', 'cp_test_whsec_not_the_real_secret').update(body).digest('hex')}`;

  const wrongSecret = await request.post(CALLBACK, { data: body, headers: { 'content-type': 'application/json', 'x-coolpay-signature': forged } });
  expect(wrongSecret.status()).toBe(401);
  expect(await wrongSecret.json()).toEqual({ error: 'invalid_signature' });
  const unsigned = await request.post(CALLBACK, { data: body, headers: { 'content-type': 'application/json' } });
  expect(unsigned.status()).toBe(401);

  // Signed with the real sandbox secret but flagged live: verified, logged, answered 200 so the shared callback
  // queue is not held, and the invoice is not touched.
  if (env.COOLPAY_CALLBACK_SECRET) {
    const liveFlag = body.replace('"sandbox":true', '"sandbox":false');
    const signed = `sha256=${createHmac('sha256', env.COOLPAY_CALLBACK_SECRET).update(liveFlag).digest('hex')}`;
    const mismatch = await request.post(CALLBACK, { data: liveFlag, headers: { 'content-type': 'application/json', 'x-coolpay-signature': signed } });
    expect(mismatch.status()).toBe(200);
    expect(await mismatch.json()).toEqual({ received: true, result: 'mode_mismatch' });
  }

  const after = await state(request, invoiceId);
  expect(after.invoice.status).toBe('Unpaid');
  expect(after.accounts).toHaveLength(0);

  // The admin view of the Gateway Log and the transactions, with secrets masked.
  await page.goto('/harness/gatewaylog.php');
  await expect(page.locator('#gatewaylog')).toContainText('Tanda tangan tidak valid');
  if (env.COOLPAY_CALLBACK_SECRET) await expect(page.locator('#gatewaylog')).toContainText('Mode tidak cocok');
  await expect(page.locator('#gatewaylog')).toContainText('Berhasil');
  const html = await page.content();
  expect(html).not.toContain(env.COOLPAY_SECRET_KEY!);
  expect(html).not.toMatch(/cp_(test|live)_(sk|whsec)_[A-Za-z0-9_-]{8,}/);
  await shot(page, '06-gateway-log.png');
});
