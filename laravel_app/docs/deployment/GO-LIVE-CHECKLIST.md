# Go-Live Checklist — Junso E-Commerce

Centang sebelum mengumumkan situs online.

## A. Server & konfigurasi
- [ ] PHP 8.3+ dengan ekstensi lengkap; OPcache aktif
- [ ] `.env` produksi terisi; `APP_ENV=production`, `APP_DEBUG=false`
- [ ] `APP_KEY` sudah di-generate
- [ ] `APP_URL` = domain final (https)
- [ ] HTTPS aktif (sertifikat valid) + redirect http→https
- [ ] `SESSION_SECURE_COOKIE=true`
- [ ] Document root web server = `public/`

## B. Aplikasi
- [ ] `composer install --no-dev --optimize-autoloader`
- [ ] `npm run build` (folder `public/build` ada)
- [ ] `php artisan migrate --force` sukses
- [ ] `php artisan db:seed --force` (5 produk + admin) — bila instalasi baru
- [ ] `php artisan storage:link`
- [ ] `php artisan optimize` (config/route/view ter-cache)
- [ ] Izin tulis `storage/` & `bootstrap/cache/`

## C. Proses latar (WAJIB)
- [ ] Queue worker berjalan (Supervisor) — uji kirim email
- [ ] Cron `schedule:run` terpasang — `php artisan schedule:list` menampilkan
      `orders:cancel-expired` & `orders:auto-complete`

## D. Data toko (SEMUA lewat /admin/settings — bukan .env)
- [ ] Rekening bank (nama, nomor, atas nama) terisi
- [ ] Alamat & **kode pos gudang** terisi (tanpa ini ongkir tidak terhitung)
- [ ] Batas bayar, auto-selesai, earn-rate poin, ambang & % diskon member sesuai
- [ ] Nomor WhatsApp CS benar
- [ ] SMTP email aktif (uji satu pesanan → email masuk)
- [ ] Biteship: API key, kurir aktif, kontak pengirim, area gudang diisi;
      **verifikasi tarif & pembuatan resi dengan 1 transaksi uji** + cek saldo
- [ ] Token webhook Biteship diisi + URL `https://<domain>/webhooks/biteship`
      didaftarkan di dashboard Biteship (status pengiriman terupdate otomatis)
- [ ] GA4 / Meta Pixel ID (bila dipakai)

## E. Konten
- [ ] Foto produk asli diunggah (mengganti placeholder)
- [ ] Konten halaman statis final (Tentang, Privasi, S&K, Pengiriman)
- [ ] Logo/favicon resmi terpasang

## F. Keamanan & akun
- [ ] Password admin diganti dari default (atau `SEED_ADMIN_PASSWORD` kuat)
- [ ] Header keamanan tampil (cek response header: `X-Frame-Options`, dll)
- [ ] CSP aktif (otomatis di `APP_ENV=production`)

## G. Uji alur end-to-end (acceptance #1)
- [ ] Daftar akun → terima email verifikasi
- [ ] Tambah ke keranjang → checkout → pilih alamat & ongkir → buat pesanan
- [ ] Email instruksi pembayaran masuk + notif admin masuk
- [ ] Upload bukti bayar → admin verifikasi (terima) → email konfirmasi
- [ ] Admin buat resi → status "dikirim" + email resi
- [ ] Tracking & status tampil di akun pelanggan
- [ ] (Setelah selesai) poin masuk ke pelanggan

## H. Pasca-online
- [ ] Backup database terjadwal
- [ ] Monitoring uptime & error log
- [ ] Sitemap dikirim ke Google Search Console (`/sitemap.xml`)
