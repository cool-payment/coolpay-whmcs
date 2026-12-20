# Changelog

Semua perubahan penting pada modul ini dicatat di sini. Format mengikuti [Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/) dan versi mengikuti [Semantic Versioning](https://semver.org/lang/id/).

## [1.0.1] - 2026-12-20

### Diubah

- Library CoolPay PHP bawaan naik ke 1.0.1 (`cool-payment/coolpay-php`). Kodenya sama, hanya nama paket dan versi di
  `User-Agent` yang berubah. Nama paket Composer modul ini sekarang `cool-payment/coolpay-whmcs`, mengikuti nama
  organisasi GitHub.

## [1.0.0] - 2026-12-19

### Ditambahkan

- Modul payment gateway CoolPay untuk WHMCS 8.10 atau lebih baru (jenis Third Party Gateway): tombol **Bayar sekarang** di halaman invoice membuka jendela pembayaran CoolPay (QRIS dan Virtual Account).
- Satu sesi pembayaran per invoice, nominal, dan mode, disimpan di tabel `mod_coolpay_sessions` (dibuat otomatis) dan dipakai ulang selama masih berlaku paling sedikit 20 menit lagi. Permintaan ke CoolPay memakai Idempotency-Key yang stabil. Sebelum sesi yang belum berakhir diganti, statusnya dibaca sekali; sesi yang sudah dibayar tidak diganti. Panggilan dari halaman invoice tanpa pengulangan, batas waktu 8 detik.
- Item invoice dikirim ke CoolPay bila jumlahnya sama dengan total, selain itu satu baris "Tagihan #<nomor invoice>". Nama, email, dan nomor telepon klien ikut dikirim.
- Pengaturan: Test Mode, pasangan sandbox (secret key dan callback secret) dan pasangan live (keterangan kolom callback secret menampilkan URL callback), metode yang diizinkan, masa berlaku sesi (1 sampai 24 jam), awalan merchant_ref (bawaan `INV-`, tidak boleh diakhiri angka, ditolak saat disimpan), dan debug log ke Module Log dengan key dan token disamarkan.
- Hanya untuk invoice dalam rupiah (IDR), rupiah bulat, Rp 10.000 sampai Rp 100.000.000. Di luar itu pelanggan melihat pesan yang jelas tanpa tombol bayar. Invoice yang hanya dikonversi ke IDR lewat "Convert To For Processing" juga ditolak.
- Callback `modules/gateways/callback/coolpay.php`: memeriksa tanda tangan `X-CoolPay-Signature` dengan callback secret sandbox dan live (401 bila tidak ada yang cocok, 400 bila data rusak, 500 bila callback secret mode aktif kosong atau salah isi, dengan Activity Log yang menyebut kolomnya tanpa isinya). Sandbox dan live memakai satu URL callback dan satu antrean, jadi callback dari mode yang tidak dipilih dengan Test Mode, atau yang field `sandbox`-nya tidak sesuai dengan secret penandatangannya, dicatat di Gateway Log dan dijawab 200 tanpa mengubah invoice. Selain itu callback mencatat pembayaran dengan `addInvoicePayment` memakai referensi CoolPay sebagai ID transaksi dan biaya CoolPay sebagai biaya transaksi. Pembayaran untuk invoice modul ini yang tidak dicatat otomatis (Test Mode, tidak ada sesi, nominal lain, mata uang lain, invoice tidak menunggu pembayaran, pembayaran ganda) mendapat satu baris Activity Log per referensi CoolPay, dengan nominalnya (tabel `mod_coolpay_notices`). Callback dari link pembayaran (`payment_link_id`) atau kode bayar terbuka (`payment_type` `open`) akun yang sama dijawab 200 dan tidak pernah dicatat ke invoice. `merchant_ref` dicocokkan persis. Callback ganda serta tagihan gagal atau kedaluwarsa hanya dicatat di Gateway Log. Bila `addInvoicePayment` gagal, callback dijawab 500 dan percobaan ulang mencatat pembayaran itu; bila baris pembayaran sudah tersimpan tetapi invoice belum ditandai lunas, percobaan ulang menandainya lunas (`processPaidInvoice`), tidak pernah dianggap callback ganda. Tagihan gagal atau kedaluwarsa berlaku per tagihan dan tidak pernah mengubah invoice. Invoice yang sudah tidak ada dijawab 200 dan dicatat. `merchant_code` tidak pernah menghentikan pembayaran. Setiap callback tercatat di Gateway Log dengan rahasia disamarkan.
- Sesi baru memakai nomor percobaan berikutnya, paling banyak lima kunci, bila CoolPay menolak Idempotency-Key yang sudah dipakai dengan isi lain atau mengembalikan sesi lama yang sudah kedaluwarsa.
- Kunci per invoice (MySQL `GET_LOCK`, menunggu paling lama 3 detik, lalu 503) supaya dua callback bersamaan tidak mencatat pembayaran dua kali. Callback tidak memanggil API CoolPay.
- Teks untuk pelanggan dalam Bahasa Indonesia dan Inggris (mengikuti bahasa klien).
- Alamat API dan jendela pembayaran dari konstanta `COOLPAY_API_BASE`/`COOLPAY_JS_BASE` harus `https://`, kecuali localhost.
- Library CoolPay untuk PHP 1.0.0 disertakan di `modules/gateways/coolpay/lib/coolpay-php`, tanpa Composer, dikunci ke commit di `bin/coolpay-php.commit`.
- Harness uji yang meniru fungsi WHMCS, unit dan integration test PHPUnit, uji end-to-end Playwright, dan `bin/build-zip.sh` (hanya dari working tree yang bersih, commit HEAD di komentar zip, gagal bila ada berkas yang memuat path build, direktori `/home` atau `/tmp`; waktu file di zip mengikuti waktu commit HEAD, atau `SOURCE_DATE_EPOCH`).

[1.0.1]: https://github.com/cool-payment/coolpay-whmcs/releases/tag/v1.0.1
[1.0.0]: https://github.com/cool-payment/coolpay-whmcs/releases/tag/v1.0.0
