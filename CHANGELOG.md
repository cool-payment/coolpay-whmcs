# Changelog

Semua perubahan penting pada modul ini dicatat di sini. Format mengikuti [Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/) dan versi mengikuti [Semantic Versioning](https://semver.org/lang/id/).

## [1.0.0] - 2026-12-16

### Ditambahkan

- Modul payment gateway CoolPay untuk WHMCS 8.10 atau lebih baru (jenis Third Party Gateway): tombol **Bayar sekarang** di halaman invoice membuka jendela pembayaran CoolPay (QRIS dan Virtual Account).
- Satu sesi pembayaran per invoice, nominal, dan mode, disimpan di tabel `mod_coolpay_sessions` (dibuat otomatis) dan dipakai ulang selama masih berlaku paling sedikit 20 menit lagi. Permintaan ke CoolPay memakai Idempotency-Key yang stabil.
- Item invoice dikirim ke CoolPay bila jumlahnya sama dengan total, selain itu satu baris "Tagihan #<nomor invoice>". Nama, email, dan nomor telepon klien ikut dikirim.
- Pengaturan: secret key, callback secret (keterangannya menampilkan URL callback), metode yang diizinkan, masa berlaku sesi (1 sampai 24 jam), awalan merchant_ref (bawaan `INV-`), dan debug log ke Module Log dengan key dan token disamarkan.
- Hanya untuk invoice dalam rupiah (IDR), rupiah bulat, Rp 10.000 sampai Rp 100.000.000. Di luar itu pelanggan melihat pesan yang jelas tanpa tombol bayar. Invoice yang hanya dikonversi ke IDR lewat "Convert To For Processing" juga ditolak.
- Callback `modules/gateways/callback/coolpay.php`: memeriksa tanda tangan `X-CoolPay-Signature` (401 bila salah, 400 bila data rusak), lalu mencatat pembayaran dengan `addInvoicePayment` memakai referensi CoolPay sebagai ID transaksi dan biaya CoolPay sebagai biaya transaksi. Callback ganda, pembayaran ganda, nominal atau mode yang tidak cocok, invoice yang tidak menunggu pembayaran, serta tagihan gagal atau kedaluwarsa hanya dicatat di Gateway Log dan tidak pernah mengubah invoice yang sudah lunas. Setiap callback tercatat di Gateway Log dengan rahasia disamarkan.
- Kunci per invoice (MySQL `GET_LOCK`) supaya dua callback bersamaan tidak mencatat pembayaran dua kali.
- Teks untuk pelanggan dalam Bahasa Indonesia dan Inggris (mengikuti bahasa klien).
- Library CoolPay untuk PHP 1.0.0 disertakan di `modules/gateways/coolpay/lib/coolpay-php`, tanpa Composer.
- Harness uji yang meniru fungsi WHMCS, unit dan integration test PHPUnit, uji end-to-end Playwright, dan `bin/build-zip.sh`.

[1.0.0]: https://github.com/coolpay-id/coolpay-whmcs/releases/tag/v1.0.0
