# CoolPay untuk WHMCS

Modul payment gateway CoolPay untuk WHMCS. Pelanggan membayar invoice dengan QRIS atau Virtual Account lewat popup CoolPay, langsung dari halaman invoice. Invoice ditandai lunas oleh server WHMCS Anda dari callback CoolPay yang ditandatangani, bukan dari browser pelanggan.

- Jenis modulnya Third Party Gateway: pelanggan membayar di popup CoolPay, jadi tidak ada data pembayaran yang lewat WHMCS.
- Satu sesi checkout untuk satu invoice dan nominal. Sesi dipakai ulang selama masih berlaku.
- Referensi CoolPay dicatat sebagai ID transaksi, dan biaya CoolPay sebagai biaya transaksi di WHMCS.
- Teks untuk pelanggan tersedia dalam Bahasa Indonesia dan Inggris, mengikuti bahasa klien.
- Tidak perlu Composer: library CoolPay untuk PHP sudah ada di dalam modul.

> **Catatan pengujian.** WHMCS adalah perangkat lunak berlisensi berbayar, dan modul ini belum dijalankan di WHMCS asli. Modul diuji dengan harness yang meniru fungsi WHMCS yang dipakai modul, sesuai dokumentasi resmi WHMCS (lihat [Pengembangan](#pengembangan)), termasuk pembayaran end-to-end lewat popup CoolPay sandbox. Coba dulu di WHMCS Anda dengan kunci sandbox sebelum memakai kunci live.

## Kebutuhan

| | Minimal |
|---|---|
| WHMCS | 8.10 |
| PHP | Versi yang didukung WHMCS Anda (8.1, 8.2, atau 8.3). Kode modul juga aman untuk PHP 7.4. |
| Ekstensi PHP | `json`, dan `curl` (disarankan; tanpa curl, modul memakai stream PHP) |
| Database | MySQL atau MariaDB milik WHMCS |
| Mata uang invoice | Rupiah (IDR) |
| Total invoice | Rp 10.000 sampai Rp 100.000.000, tanpa sen |

Anda juga perlu akun merchant CoolPay. Kunci rahasia dan callback secret ada di Dashboard CoolPay, menu **Integrasi**.

**Satu akun CoolPay untuk satu instalasi WHMCS.** Satu akun hanya punya satu URL callback. Jadi WHMCS atau toko lain yang memakai akun yang sama tidak akan menerima callback pembayarannya. Pakai akun merchant terpisah untuk setiap instalasi atau toko.

URL callback itu juga menerima pembayaran dari link pembayaran dan kode bayar terbuka. Modul tidak pernah mencatatnya ke invoice.

## Pemasangan

1. Unduh `coolpay-whmcs-<versi>.zip`, lalu ekstrak.
2. Unggah folder `modules/` dari zip ke folder utama WHMCS Anda (folder yang berisi `configuration.php`). Gabungkan dengan folder `modules/` yang sudah ada. Hasilnya tiga bagian baru:
   - `modules/gateways/coolpay.php`
   - `modules/gateways/coolpay/` (kelas modul, teks bahasa, dan library CoolPay)
   - `modules/gateways/callback/coolpay.php`
3. Di admin WHMCS buka **Configuration > System Settings > Payment Gateways** (di versi lama **Setup > Payments > Payment Gateways**), tab **All Payment Gateways**, lalu klik **CoolPay**.
4. Isi pengaturan di bawah ini, lalu simpan.

Pakai file zip rilis, bukan salinan utuh repo ini. Folder lain di repo ini (tes, harness) tidak boleh diunggah ke server WHMCS.

## Pengaturan

| Kolom | Keterangan |
|---|---|
| Display Name | Nama metode yang dilihat pelanggan (kolom bawaan WHMCS). Bawaan "CoolPay". |
| Test Mode | Dicentang: modul memakai pasangan kunci sandbox (pembayaran percobaan). Tidak dicentang: pasangan live. |
| Secret key sandbox | Diawali `cp_test_sk_`. Dipakai untuk membuat sesi checkout saat Test Mode dicentang. |
| Callback secret sandbox | Diawali `cp_test_whsec_`. Keterangan kolom ini menampilkan URL callback WHMCS Anda. |
| Secret key live | Diawali `cp_live_sk_`. Dipakai saat Test Mode tidak dicentang. |
| Callback secret live | Diawali `cp_live_whsec_`. |
| Metode yang diizinkan | Kosongkan untuk menawarkan semua metode yang aktif di akun CoolPay Anda. Atau isi kode metode, dipisah koma: `qris`, `va_bca`, `va_mandiri`, `va_bni`, `va_bri`, `va_permata`, `va_cimb`. |
| Masa berlaku sesi (detik) | Bawaan 86400 (24 jam), paling sedikit 3600 (1 jam), paling lama 86400. Saat invoice dibuka lagi, sesi yang sisa waktunya kurang dari 20 menit diganti sesi baru. |
| Awalan merchant_ref | Bawaan `INV-`, sehingga referensi di CoolPay menjadi `INV-<ID invoice>`. Boleh berisi huruf, angka, titik, garis bawah, atau tanda minus, paling panjang 20 karakter. Tidak boleh diakhiri angka (dengan angka di akhir, `INV1` + invoice 23 sama dengan `INV` + invoice 123). WHMCS menolak nilai lain saat disimpan. Jangan ubah selama masih ada invoice yang menunggu pembayaran: callback dengan awalan lama tidak dikenali lagi. |
| Debug log | Mencatat permintaan ke CoolPay di Module Log (**Configuration > System Logs > Module Log**; aktifkan juga logging di halaman itu). Kunci dan token disamarkan. |
| Convert To For Processing | Hanya muncul jika WHMCS Anda punya lebih dari satu mata uang. Biarkan kosong. CoolPay hanya untuk invoice yang memang dalam rupiah. Invoice mata uang lain tidak menampilkan tombol bayar, dan callback-nya tidak dicatat. |

Isi **kedua callback secret**, juga untuk mode yang tidak sedang Anda pakai. Sandbox dan live memakai satu URL callback dan satu antrean pengiriman. Callback yang ditolak dikirim ulang sampai sekitar satu jam dan menahan semua callback berikutnya, termasuk pembayaran live. Jika kedua secret terisi, callback dari mode yang tidak dipakai tetap dikenali, dicatat "Mode lain, diabaikan" di Gateway Log, dan dibalas 200 tanpa mengubah invoice.

Kunci yang dimasukkan ke kolom mode lain (misalnya `cp_live_sk_...` di kolom sandbox) dianggap kosong. Jika callback secret mode aktif kosong atau salah isi, callback dibalas 500 (CoolPay mengirim ulang). Activity Log lalu menyebut kolom yang perlu diperbaiki, tanpa menampilkan isinya. Callback secret mode lain yang salah isi juga dicatat di Activity Log, tetapi nilainya tidak dipakai.

Modul tidak pernah mencatat kunci di log. Namun di PHP 8.1, PHP tetap bisa menyertakan argumen fungsi (termasuk kunci) di stack trace exception. Biarkan `zend.exception_ignore_args=On` di server produksi (nilai bawaan `php.ini-production`).

## Memasang URL callback

1. URL callback Anda: `https://<alamat-whmcs-anda>/modules/gateways/callback/coolpay.php`. Alamatnya mengikuti **System URL** WHMCS dan juga tertulis di keterangan kolom callback secret.
2. Buka Dashboard CoolPay, menu **Integrasi**, tab **Callback**. Tempel URL tersebut, lalu simpan. Lakukan untuk mode Sandbox dan mode Live.
3. Pastikan URL itu bisa diakses dari internet lewat HTTPS dan tidak diblokir firewall, WAF, proteksi bot, atau mode perawatan. CoolPay mengirim `POST` tanpa cookie.

Balasan URL callback (berguna saat memeriksa riwayat callback di Dashboard CoolPay):

| Kode | Arti |
|---|---|
| 200 | Diterima. Termasuk callback yang sengaja tidak dicatat sebagai pembayaran (misalnya callback mode lain). Alasannya ada di Gateway Log. |
| 400 | Isi callback rusak. |
| 401 | Tanda tangan tidak cocok dengan callback secret sandbox maupun live. |
| 405 | Bukan permintaan `POST`. |
| 500 | Callback secret mode aktif (Test Mode) kosong atau salah isi, atau pembayaran gagal dicatat. CoolPay mencoba lagi. |
| 503 | Modul tidak aktif di WHMCS, atau invoice sedang diproses callback lain (callback menunggu paling lama 3 detik). CoolPay mencoba lagi. |

CoolPay menunggu balasan paling lama 10 detik. Lewat dari itu, pengiriman diulang dan menahan callback lain di antrean akun Anda. Karena itu callback modul ini tidak memanggil API CoolPay (keputusan diambil dari data yang tersimpan) dan menunggu kunci invoice paling lama 3 detik.

## Alur pembayaran

1. Pelanggan membuka invoice yang belum dibayar dengan metode CoolPay. Modul membuat sesi checkout di CoolPay, atau memakai sesi yang masih berlaku untuk invoice dan nominal yang sama. Lalu modul menampilkan tombol **Bayar sekarang**.
2. Tombol itu membuka popup CoolPay. Pelanggan memilih QRIS atau Virtual Account, lalu membayar.
3. CoolPay mengirim callback. Modul memeriksa tanda tangan, mode, invoice, mata uang, dan nominal. Lalu modul mencatat pembayaran dengan fungsi WHMCS `addInvoicePayment`: ID transaksi berisi referensi CoolPay, jumlah berisi nominal, dan biaya berisi biaya CoolPay. WHMCS menandai invoice lunas dan menjalankan proses biasanya (email, aktivasi layanan).
4. Setelah popup menampilkan "Lunas", pelanggan kembali ke invoice dengan `paymentsuccess=true`. Status invoice hanya berubah oleh callback. Jika callback belum sampai, invoice masih terlihat belum dibayar untuk sementara. Muat ulang halaman setelah beberapa detik, dan status lunas akan tampil.

Aturan yang perlu Anda ketahui:

- **Hanya invoice Unpaid atau Payment Pending** yang dilunasi otomatis. Pembayaran untuk invoice Cancelled, Draft, Refunded, atau Collections tidak dicatat. Pembayarannya tercatat di Gateway Log dan Activity Log untuk Anda periksa.
- **Callback yang sama datang lagi** (referensi yang sama): diabaikan, jadi pembayaran tidak tercatat dua kali.
- **Pembayaran ganda** (pembayaran kedua dengan referensi lain untuk invoice yang sudah lunas): tidak dicatat, tetapi tercatat "Pembayaran ganda" di Gateway Log dan Activity Log. Kembalikan dana pelanggan secara manual.
- **Tagihan gagal atau kedaluwarsa**: status ini berlaku untuk satu tagihan CoolPay, bukan untuk invoice. Pelanggan bisa memilih metode lain di sesi yang sama, dan tagihan dari sesi lama tetap bisa dibayar sampai sesi itu berakhir. Modul hanya mencatatnya di Gateway Log ("Tagihan gagal" atau "Tagihan kedaluwarsa"). Invoice tidak pernah diubah, baik yang belum dibayar maupun yang sudah lunas.
- **Beberapa sesi untuk satu invoice**: sesi yang sisa waktunya kurang dari 20 menit (atau dengan nominal lain) diganti sesi baru. Pembayaran di sesi lama tetap dicatat jika nominalnya sama dengan salah satu sesi yang pernah dibuat modul untuk invoice itu. Sebelum mengganti sesi yang belum berakhir, modul membaca statusnya sekali di CoolPay. Jika sudah dibayar, pelanggan melihat "Pembayaran Anda sudah diterima dan sedang dicatat" dan tidak diberi sesi baru. Panggilan ke CoolPay dari halaman invoice tidak diulang dan dibatasi 8 detik, supaya halaman tidak tertahan.
- **Nominal**: hanya nominal yang memang dibuat modul ini untuk invoice itu yang diterima. Jika total invoice berubah (misalnya ada pembayaran sebagian atau item baru), membuka invoice lagi membuat sesi baru dengan sisa tagihan.
- **Mode**: pembayaran sandbox tidak pernah melunasi invoice saat Test Mode tidak dicentang, dan pembayaran live tidak dicatat otomatis saat Test Mode dicentang. Pembayaran **live** untuk invoice modul ini yang diabaikan karena Test Mode masih dicentang juga tercatat di Activity Log, supaya Anda bisa memeriksanya dan mencatatnya manual.
- **Activity Log untuk pembayaran yang tidak dicatat**: setiap pembayaran untuk invoice modul ini yang tidak dicatat otomatis (Test Mode, tidak ada sesi, nominal lain, mata uang lain, invoice tidak menunggu pembayaran, pembayaran ganda) mendapat satu baris Activity Log berisi referensi CoolPay dan nominalnya. Callback kiriman ulang tidak menambah baris baru.
- **Link pembayaran dan kode bayar terbuka**: callback yang membawa `payment_link_id` atau `payment_type` `open` berasal dari fitur lain di akun CoolPay, bukan dari sesi checkout modul ini. Callback itu dibalas 200, dicatat "Bukan pembayaran invoice", dan tidak pernah dicatat ke invoice, walaupun `merchant_ref`-nya mirip.
- **merchant_ref** dicocokkan persis: awalan dengan huruf besar dan kecil yang sama, lalu hanya angka ID invoice.
- **Pengembalian dana** tidak bisa dilakukan dari WHMCS. Kembalikan dana sendiri, lalu catat sebagai refund manual di invoice.

## Uji coba di sandbox

1. Centang **Test Mode**, isi **Secret key sandbox** (`cp_test_sk_...`) dan **Callback secret sandbox** (`cp_test_whsec_...`), lalu pasang URL callback untuk mode Sandbox di Dashboard CoolPay. WHMCS Anda harus bisa dihubungi dari internet.
2. Buat invoice dalam rupiah untuk klien uji dengan metode pembayaran CoolPay, lalu buka invoice itu dari area klien.
3. Klik **Bayar sekarang**, pilih misalnya **BCA Virtual Account**, lalu salin nomor VA-nya. Untuk QRIS, tekan **Salin isi QR**.
4. Di Dashboard CoolPay buka **Integrasi**, **Sandbox**, **Simulasi pembayaran**. Tempel nomor VA atau isi QR di **Simulator pembayaran**, tekan **Cari**, lalu **Bayar**.
5. Popup menampilkan "Lunas". Invoice menjadi Paid dengan referensi CoolPay di daftar transaksi, dan biaya CoolPay tercatat. Di **Billing > Gateway Log** ada baris CoolPay dengan hasil "Berhasil".
6. Untuk menguji tagihan gagal atau kedaluwarsa, pakai tombol **Gagal** atau **Kedaluwarsa** pada transaksi uji di halaman yang sama.

Pembayaran di sandbox tidak memakai uang sungguhan. Jika sudah siap, isi pasangan live (`cp_live_...`), pasang URL callback untuk mode Live, lalu hilangkan centang **Test Mode**. Biarkan pasangan sandbox tetap terisi. Sesi sandbox lama tidak dipakai lagi di mode live.

## Pemecahan masalah

**Tombol Bayar sekarang tidak muncul**

Pesan di tempat tombol menjelaskan sebabnya:

- "hanya tersedia untuk tagihan dalam Rupiah (IDR)": mata uang invoice (mata uang klien) bukan IDR.
- "minimal Rp 10.000" atau "maksimal Rp 100.000.000": total invoice di luar batas CoolPay.
- "hanya untuk tagihan dalam rupiah bulat": total invoice punya sen.
- "belum siap dipakai": kunci rahasia untuk mode yang dipilih (Test Mode) kosong atau bukan kunci mode itu. Activity Log menyebut mode yang dimaksud.
- "Pembayaran belum bisa dibuka": CoolPay menolak permintaan atau tidak bisa dihubungi. Penyebabnya tercatat di **Configuration > System Logs** (Activity Log) beserta request id CoolPay. Penyebab yang sering terjadi:
  - IP server WHMCS belum ada di daftar IP yang diizinkan (Dashboard CoolPay, Pengaturan, Keamanan, Akses API),
  - kode metode yang diizinkan salah ketik,
  - server tidak bisa membuka `https://api.coolpay.id`.

**Pelanggan sudah membayar tapi invoice belum lunas**

Buka **Billing > Gateway Log** dan cari baris CoolPay:

| Hasil | Penyebab |
|---|---|
| (tidak ada baris) | Callback tidak sampai. Periksa URL callback di Dashboard CoolPay, firewall, WAF, Cloudflare, atau mode perawatan. |
| Tanda tangan tidak valid | Callback secret di WHMCS berbeda dengan di Dashboard CoolPay, atau callback secret mode itu belum diisi. |
| Rahasia callback belum diisi | Kolom callback secret untuk mode aktif (Test Mode) kosong. CoolPay mencoba lagi. Setelah kolomnya diisi, kirim ulang dari dashboard jika perlu. |
| Rahasia callback salah isi | Kolom callback secret mode aktif berisi nilai lain, misalnya callback secret mode lain, kunci rahasia, atau teks dengan spasi. Activity Log menyebut kolomnya. CoolPay mencoba lagi. |
| Mode lain, diabaikan | Callback dari mode yang tidak dipilih dengan Test Mode. Jika pembayaran itu memang harus dicatat, periksa Test Mode lalu catat manual. |
| Mode tidak cocok | Field `sandbox` di callback tidak sesuai dengan callback secret yang menandatanganinya. Callback diabaikan. |
| Nominal tidak cocok | Nominal pembayaran bukan nominal sesi yang dibuat modul untuk invoice itu. Juga tercatat di Activity Log. |
| Bukan pembayaran invoice | Pembayaran lewat link pembayaran atau kode bayar terbuka dari akun CoolPay yang sama. Tidak dicatat ke invoice. Tidak perlu tindakan di WHMCS. |
| Mata uang tidak cocok | Invoice bukan dalam rupiah. |
| Invoice tidak dikenal | merchant_ref memakai awalan lain (awalan sudah diubah, atau akun CoolPay ini juga dipakai toko lain, yang tidak didukung). |
| Invoice tidak ditemukan | Awalan cocok, tetapi invoice dengan ID itu tidak ada atau sudah dihapus. Dibalas 200. Jika uang sudah masuk, catat manual atau kembalikan dana. |
| Tagihan gagal, Tagihan kedaluwarsa | Status satu tagihan CoolPay, bukan invoice. Invoice tidak diubah, dan pelanggan masih bisa membayar dengan metode lain. Tidak perlu tindakan. |
| Invoice sedang diproses, dicoba lagi nanti | Callback lain untuk invoice yang sama sedang dicatat (ditunggu paling lama 3 detik). CoolPay mencoba lagi. |
| Invoice tidak menunggu pembayaran | Invoice berstatus Cancelled, Draft, Refunded, atau Collections. Catat manual jika perlu. |
| Pembayaran ganda | Invoice sudah lunas oleh transaksi lain. Kembalikan dana pelanggan. |
| Gagal mencatat pembayaran | Ada kesalahan saat mencatat di WHMCS. Detailnya ada di baris log. Callback dibalas 500 dan CoolPay mencoba lagi. Selama invoice belum lunas, percobaan ulang tidak dianggap callback ganda. |
| Berhasil (dilanjutkan) | Pembayaran ini sudah tercatat pada percobaan sebelumnya, tetapi WHMCS belum sempat menandai invoice lunas (misalnya hook modul lain gagal). Percobaan ulang menandai invoice lunas. |
| Callback ganda | Callback yang sama sudah tercatat. Tidak perlu tindakan. |

Riwayat callback dan tombol kirim ulang ada di Dashboard CoolPay, menu **Callback**. CoolPay mengulang callback yang gagal secara otomatis. Setelah penyebabnya diperbaiki, kirim ulang dari dashboard. Callback yang sama tidak akan mencatat pembayaran dua kali.

Modul ini tidak punya pengecekan berkala lewat cron: invoice hanya dilunasi oleh callback.

**Menyembunyikan CoolPay sementara.** Jangan nonaktifkan modul di halaman Payment Gateways selama masih ada invoice yang bisa dibayar dengan CoolPay. WHMCS membalas 503 untuk callback ke modul yang tidak aktif, sehingga pembayaran tidak tercatat dan antrean callback akun Anda tertahan. Untuk menyembunyikan CoolPay dari halaman pesanan, hilangkan centang **Show on Order Form** pada pengaturan modul. Callback tetap diterima.

## Data yang disimpan modul

Modul membuat tabel `mod_coolpay_sessions` saat invoice pertama dibuka. Isinya: ID invoice, ID dan token sesi CoolPay, nominal, mode, dan waktu kedaluwarsa. Tabel ini dipakai untuk memakai ulang sesi dan memeriksa nominal callback, jadi jangan dihapus selama masih ada invoice yang menunggu pembayaran. Setiap sesi disimpan sebagai baris sendiri, jadi dua halaman invoice yang dibuka bersamaan tidak saling menimpa.

Tabel `mod_coolpay_notices` dibuat saat pertama kali ada pembayaran yang tidak dicatat otomatis. Isinya hanya referensi CoolPay dan ID invoice, supaya Activity Log tidak mencatat referensi yang sama dua kali.

Untuk melepas modul:

1. Nonaktifkan CoolPay di halaman Payment Gateways.
2. Hapus ketiga bagian modul dari folder `modules/`.
3. Hapus tabel `mod_coolpay_sessions` dan `mod_coolpay_notices` jika tidak diperlukan lagi.

## Pakai AI?

Modul ini dipasang tanpa coding. Kalau Anda mengubah situs dengan bantuan asisten AI coding seperti Claude Code, Codex, atau Cursor, pasang skill CoolPay di folder proyek Anda. Dengan skill ini, AI tahu cara kerja CoolPay dan tidak menulis ulang yang sudah dikerjakan modul ini.

```bash
npx skills add cool-payment/skills
```

Panduan lengkap: [coolpay.id/docs/ai-coding](https://coolpay.id/docs/ai-coding).

## Pengembangan

```bash
composer install
bin/sync-sdk.sh                 # salin coolpay-php dari commit di bin/coolpay-php.commit ke modules/gateways/coolpay/lib/coolpay-php
vendor/bin/phpcs                # PHPCompatibility, PHP 7.4 ke atas, untuk folder modules/
WHMCS_DB_ENV=/path/db.env vendor/bin/phpunit
bin/build-zip.sh                # dist/coolpay-whmcs-<versi>.zip
```

Library yang disertakan dikunci ke satu commit coolpay-php di `bin/coolpay-php.commit`. `bin/sync-sdk.sh` (juga dijalankan oleh `bin/build-zip.sh`) mengambil file dari commit itu, bukan dari working tree. Skrip ini berhenti jika `../coolpay-php` tidak punya commit itu, atau jika HEAD-nya mengubah `src/`, `init.php`, atau `LICENSE`. Untuk pindah ke library yang lebih baru: tulis commit lengkapnya di `bin/coolpay-php.commit`, jalankan sync, uji, lalu commit.

`bin/build-zip.sh` hanya membangun dari checkout yang bersih:

- berhenti jika working tree berisi perubahan,
- menulis commit HEAD di komentar zip,
- berhenti jika ada file di zip yang memuat path build, direktori `/home`, atau `/tmp`.

### Harness uji (bukan WHMCS)

WHMCS butuh lisensi, jadi tes memakai harness di `tests/harness/whmcs/`. Harness ini meniru bagian WHMCS yang dipakai modul, dengan tanda tangan dan perilaku sesuai dokumentasi developer WHMCS:

- `getGatewayVariables`, `checkCbInvoiceID`, `checkCbTransID`, `logTransaction`, `addInvoicePayment`, `localAPI('GetInvoice')`, `logActivity`, `logModuleCall`, `App::load_function`;
- `WHMCS\Database\Capsule` (illuminate/database) dan `WHMCS\Config\Setting`;
- tabel `tblinvoices`, `tblinvoiceitems`, `tblaccounts`, `tblgatewaylog`, `tblclients`, `tblcurrencies`, `tblpaymentgateways`, `tblconfiguration`, `tblactivitylog`, `tblmodulelog` dengan kolom yang dipakai fungsi-fungsi itu;
- halaman `viewinvoice.php` yang memanggil `coolpay_link()` seperti template invoice WHMCS, dan halaman `harness/gatewaylog.php` seperti Gateway Log.

Tes butuh MySQL atau MariaDB dengan database khusus tes, karena setiap tes mengosongkannya. Isi file `WHMCS_DB_ENV` dengan `DB_HOST`, `DB_PORT`, `DB_TEST_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD`. Atau pakai variabel `WHMCS_DB_HOST`, `WHMCS_DB_PORT`, `WHMCS_DB_NAME`, `WHMCS_DB_USER`, dan `WHMCS_DB_PASSWORD`. Integration test menjalankan file callback asli lewat `php -S`.

### Uji end-to-end

Playwright di `e2e/` membayar invoice di harness lewat popup CoolPay dan simulator pembayaran di dashboard sandbox. Tes lalu memeriksa invoice lunas, ID transaksi, biaya, dan penolakan callback palsu:

```bash
WHMCS_DB_ENV=/path/db.env php tests/harness/setup.php --docroot=build/whmcs \
  --system-url=http://localhost:8086 --coolpay-env=/path/merchant.env --reset
php -S localhost:8086 -t build/whmcs build/whmcs/router.php
cd e2e && npm ci
COOLPAY_ENV_FILE=/path/merchant.env HARNESS_URL=http://localhost:8086 npx playwright test
```

File `merchant.env` berisi `COOLPAY_SECRET_KEY`, `COOLPAY_CALLBACK_SECRET`, `COOLPAY_API_BASE`, `COOLPAY_JS_BASE`, `COOLPAY_DEV_API`, `COOLPAY_DEV_ORIGIN`, `COOLPAY_DASHBOARD_EMAIL`, dan `COOLPAY_DASHBOARD_PASSWORD` untuk akun merchant sandbox. File ini boleh juga berisi `COOLPAY_LIVE_SECRET_KEY` dan `COOLPAY_LIVE_CALLBACK_SECRET` untuk pasangan live. Harness menyalakan Test Mode. Uji ini hanya mau berjalan dengan kunci sandbox.

Untuk pengembangan, alamat API dan popup bisa diarahkan ke server lain lewat konstanta di `configuration.php` WHMCS (tidak tampil di halaman pengaturan):

```php
define('COOLPAY_API_BASE', 'https://api.coolpay.id');
define('COOLPAY_JS_BASE', 'https://coolpay.id');
```

Alamat harus memakai `https://`. `http://` hanya diterima untuk `localhost`, `127.0.0.1`, dan `::1`. Alamat lain kembali ke alamat produksi.

## Lisensi

MIT. Lihat [LICENSE](LICENSE).
