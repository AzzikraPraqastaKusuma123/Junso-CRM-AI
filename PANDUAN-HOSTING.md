# Panduan Hosting Junso CRM

Panduan ini untuk memindahkan CRM dari komputer lokal ke server hosting tanpa kehilangan data.

## Syarat server

- PHP 8.3 atau lebih baru, dengan ekstensi: pdo_mysql, mbstring, openssl, zip, gd, curl, intl, fileinfo
- MySQL 8 atau MariaDB 10.6 ke atas
- Composer 2 dan Node.js 20 ke atas, atau build aset dari komputer lokal lalu unggah folder `public/build`
- Akses cron, karena sinkronisasi, briefing AI, dan backup berjalan lewat jadwal
- SSL aktif untuk domain CRM

Hosting yang cocok: VPS, atau shared hosting yang menyediakan SSH dan cron.

## Langkah 1. Siapkan data dari komputer lokal

1. Login sebagai Administrator, buka menu **Backup Data**.
2. Klik **Buat Backup Lengkap**, lalu unduh file `junso-lengkap-....zip`.
3. Salin nilai `APP_KEY` dari file `.env` lokal dan simpan di tempat aman. Jangan kirim lewat chat.

`APP_KEY` wajib sama di server. Kunci API marketplace dan Gemini disimpan terenkripsi di database. Kalau `APP_KEY` berbeda, semua kunci itu tidak bisa dibuka dan harus diisi ulang.

## Langkah 2. Unggah kode

Unggah seluruh folder proyek ke server, kecuali `node_modules`, `vendor`, `.env`, dan isi `storage/logs`.

Arahkan document root domain ke folder `public`, bukan ke folder utama proyek.

## Langkah 3. Atur .env

1. Salin `.env.production.example` menjadi `.env`.
2. Isi `APP_KEY` dengan nilai dari komputer lokal.
3. Isi `APP_URL` dengan domain HTTPS, lalu `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD`.
4. Pastikan `APP_ENV=production` dan `APP_DEBUG=false`.

## Langkah 4. Pulihkan database dan file

Ekstrak ZIP backup lengkap, lalu ikuti `PETUNJUK-PEMULIHAN.txt` di dalamnya. Ringkasnya:

```bash
gunzip -c database/junso-backup-XXXX.sql.gz | mysql -u USER -p NAMA_DATABASE
cp -r files/private/* storage/app/private/
cp -r files/public/*  storage/app/public/
```

Cara ini sudah diuji: database hasil pemulihan berisi 49 tabel dan 7.510 baris, semuanya sama persis dengan aslinya.

## Langkah 5. Perintah pemasangan

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan storage:link
php artisan optimize
chmod -R 775 storage bootstrap/cache
```

`php artisan optimize` menyimpan cache config, route, dan tampilan supaya lebih cepat. Setiap kali `.env` diubah, jalankan ulang perintah itu.

## Langkah 6. Cron untuk jadwal otomatis

Tambahkan satu baris ini di cron server:

```
* * * * * cd /path/ke/proyek && php artisan schedule:run >> /dev/null 2>&1
```

Jadwal yang ikut berjalan antara lain:

- Sinkronisasi TikTok, Shopee, dan website setiap beberapa menit
- Briefing AI per role pagi dan pukul 17.00 WIB
- Backup database setiap hari pukul 02.30 WIB, disimpan 14 hari
- Pembersihan log pukul 03.00 WIB

Saat ini tidak ada job antrean, jadi queue worker belum wajib.

## Langkah 7. Setelah online

- Ubah alamat webhook dan Redirect URI di dashboard TikTok Shop, TikTok Content, dan Shopee ke domain baru.
- Isi `PUBLIC_FORM_HOST` kalau form affiliate memakai domain khusus.
- Login sebagai Administrator, buka **Monitor Token dan AI**, pastikan semua kanal terhubung.
- Ganti kata sandi semua akun yang belum pernah diganti.
- Seminggu sekali, unduh satu backup lengkap dan simpan di Google Drive atau flashdisk. Backup di server ikut hilang kalau servernya rusak.

## Update kode berikutnya

```bash
php artisan down
# unggah kode baru
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize
php artisan up
```

Selalu buat backup lengkap dulu sebelum update.
