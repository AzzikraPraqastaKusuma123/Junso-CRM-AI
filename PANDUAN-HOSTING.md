# Panduan Hosting Junso CRM

Panduan ini untuk memindahkan CRM dari komputer lokal ke server hosting tanpa kehilangan data.

Memakai Hostinger paket Single Web Hosting dengan domain junso.id? Langsung ke bagian **Hostinger: paket Single Web Hosting junso.id** di bawah. Bagian umum di atasnya untuk VPS atau hosting lain.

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
php artisan optimize
chmod -R 775 storage bootstrap/cache
```

`php artisan optimize` menyimpan cache config, route, dan tampilan supaya lebih cepat. Setiap kali `.env` diubah, jalankan ulang perintah itu.

`php artisan storage:link` tidak perlu. Semua file CRM disimpan privat dan dibuka lewat link bertanda tangan.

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

---

# Hostinger: paket Single Web Hosting junso.id

Bagian ini khusus untuk akun Hostinger Anda: paket Single Web Hosting, domain junso.id, PHP 8.4, MySQL, dan akses SSH.

## Penting sebelum mulai

**Toko junso.id sudah berjalan di hosting ini.** Pengecekan tanggal 9 Desember 2026: junso.id mengarah ke server Hostinger, halaman toko tampil, dan API bridge yang dipakai CRM menjawab.

- Jangan unggah CRM ke `public_html` milik junso.id.
- Jangan klik **Upload file**, **Hubungkan Git**, atau **Instal aplikasi** di kotak "Tambahkan situs web Anda". Ketiganya menulis ke folder toko dan bisa menimpa toko.
- CRM dipasang di subdomain **crm.junso.id** dengan folder sendiri, terpisah dari toko.

## Batasan paket Single dan dampaknya

Angka dari halaman resmi batasan paket Hostinger versi 6:

| Batasan          | Paket Single        | Dampak untuk CRM                                        |
| ---------------- | ------------------- | ------------------------------------------------------- |
| Website          | 1                   | CRM masuk sebagai subdomain dari junso.id               |
| Database         | 2                   | Toko kemungkinan sudah memakai 1, CRM memakai 1, sisa 0 |
| CPU dan RAM      | 1 core, 1 GB        | Dipakai bersama toko                                    |
| PHP worker       | 20                  | Cukup untuk tim kecil                                   |
| Disk             | 10 GB, 200.000 file | CRM sekitar 50 MB dan 10 ribu file                      |
| Backup Hostinger | Tidak termasuk      | Wajib unduh backup CRM sendiri tiap minggu              |

CRM menarik data TikTok setiap 2 sampai 15 menit. Di paket Single, CPU dipakai bersama toko. Kalau toko terasa lambat setelah CRM online, naikkan paket ke Premium atau Business, atau pindahkan CRM ke VPS KVM 2 dengan bagian umum panduan ini.

## Langkah H1. Buat subdomain crm.junso.id

1. hPanel, pilih website **junso.id**, lalu menu **Domain**, lalu **Subdomain**.
2. Isi `crm`, lalu buat.
3. Catat folder subdomain yang tampil di daftar. Biasanya `public_html/crm`.
4. Menu **Keamanan**, lalu **SSL**. Pastikan crm.junso.id sudah mendapat SSL. Kalau belum, pasang SSL gratis.

## Langkah H2. Buat database

1. Menu **Database**, lalu **Database MySQL**.
2. Buat database baru, user baru, dan kata sandi yang kuat.
3. Catat nama database dan nama user. Keduanya berawalan `u` dan angka, misalnya `u123456789_crm`.
4. Simpan kata sandi di pengelola sandi. Jangan kirim lewat chat.

## Langkah H3. Atur PHP

1. Menu **Tingkat lanjut**, lalu **Konfigurasi PHP**.
2. Versi PHP: **8.4**.
3. Tab ekstensi: pastikan `intl`, `zip`, `gd`, `fileinfo`, `mbstring`, `pdo_mysql`, dan `curl` aktif.
4. Tab opsi PHP: `memory_limit` 512M, `max_execution_time` 300, `upload_max_filesize` 64M, `post_max_size` 64M.

## Langkah H4. Siapkan paket dan backup di laptop

1. Di laptop, buka PowerShell di folder `Junso-CRM-AI`, lalu jalankan:

    ```powershell
    powershell -ExecutionPolicy Bypass -File scripts\buat-paket-hostinger.ps1
    ```

    Hasilnya file `junso-crm-TANGGAL.zip` di folder `Documents\Juson\paket-hostinger`. Paket ini sudah berisi tampilan hasil build. Tidak ada `.env`, vendor, log, atau data privat di dalamnya.

2. Login CRM sebagai Administrator, buka **Backup Data**, klik **Buat Backup Lengkap**, lalu unduh file `junso-lengkap-....zip`.
3. Buka file `.env` di laptop dan salin nilai `APP_KEY` ke catatan pribadi. Jangan kirim lewat chat.

## Langkah H5. Aktifkan SSH

1. Menu **Tingkat lanjut**, lalu **Akses SSH**, lalu aktifkan.
2. Catat IP, port, dan username. Port Hostinger biasanya `65002`.
3. Dari PowerShell di laptop:

    ```powershell
    ssh -p 65002 u123456789@IP_SERVER
    ```

## Langkah H6. Unggah paket di luar public_html

1. hPanel, buka **File manager**.
2. Masuk ke folder `domains/junso.id`, yaitu satu tingkat di atas `public_html`.
3. Buat folder `crm-app`, unggah zip paket ke dalamnya, lalu klik **Extract**.
4. Unggah juga file backup lengkap ke folder `domains/junso.id`.

Kode CRM sengaja di luar `public_html`, jadi file `.env` dan kode tidak bisa dibuka dari browser.

## Langkah H7. Hubungkan subdomain ke folder public CRM

Lewat SSH:

```bash
cd ~/domains/junso.id
ls -la public_html/crm
```

Folder itu harus kosong atau hanya berisi file bawaan Hostinger. Kalau isinya file lain, berhenti dan cek lagi. Jika sudah aman:

```bash
rm -rf public_html/crm
ln -s ~/domains/junso.id/crm-app/public public_html/crm
```

Kalau di Langkah H1 folder subdomain berbeda, ganti `public_html/crm` dengan folder itu.

## Langkah H8. Atur .env

```bash
cd ~/domains/junso.id/crm-app
cp .env.production.example .env
nano .env
```

Isi nilai berikut, lalu simpan dengan Ctrl+O, Enter, Ctrl+X:

- `APP_KEY`: tempel dari catatan pribadi Anda, harus sama persis dengan laptop
- `APP_URL=https://crm.junso.id`
- `DB_HOST=localhost`
- `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`: dari Langkah H2

## Langkah H9. Pasang dan pulihkan data

```bash
cd ~/domains/junso.id/crm-app
php -v
composer2 install --no-dev --optimize-autoloader
```

`php -v` harus menampilkan 8.4. Kalau perintah `composer2` tidak ada, pakai `composer`.

Pulihkan database dan file dari backup lengkap:

```bash
cd ~/domains/junso.id
unzip junso-lengkap-XXXX.zip -d pulih
gunzip -c pulih/database/junso-backup-XXXX.sql.gz | mysql -h localhost -u NAMA_USER -p NAMA_DATABASE
cp -r pulih/files/private/. crm-app/storage/app/private/
rm -rf pulih junso-lengkap-XXXX.zip
```

Ganti `XXXX`, `NAMA_USER`, dan `NAMA_DATABASE` sesuai milik Anda. Kata sandi database diminta saat perintah `mysql` berjalan.

Selesaikan pemasangan:

```bash
cd ~/domains/junso.id/crm-app
php artisan migrate --force
php artisan optimize
chmod -R 775 storage bootstrap/cache
```

Buka https://crm.junso.id dan login dengan akun yang sama seperti di laptop.

Kalau halaman tidak terbuka karena symlink di Langkah H7 ditolak server, pakai cara cadangan: salin isi `crm-app/public` ke folder subdomain, lalu di `index.php` folder itu ganti setiap `__DIR__.'/../` menjadi `__DIR__.'/../../crm-app/`. Dengan cara ini, folder `public/build` perlu disalin ulang setiap update.

## Langkah H10. Pasang cron

1. Lewat SSH, jalankan `which php` dan catat hasilnya, misalnya `/usr/bin/php`.
2. hPanel, menu **Tingkat lanjut**, lalu **Cron Jobs**, pilih **Custom**.
3. Perintah:

    ```
    /usr/bin/php /home/u123456789/domains/junso.id/crm-app/artisan schedule:run
    ```

4. Jadwal: setiap menit, `* * * * *`. Kalau hPanel tidak menerima setiap menit, pakai setiap 5 menit. Pemantauan LIVE jadi kurang cepat, tetapi yang lain tetap jalan.

## Langkah H11. Pindah dari laptop ke server

Lakukan berurutan di hari yang sama:

1. Matikan CRM di laptop: hentikan `php artisan schedule:work` atau scheduler lain, lalu matikan ngrok. Kalau CRM laptop dan server sama-sama jalan, keduanya memperbarui token TikTok bergantian dan salah satunya akan terputus.
2. TikTok Partner Center: ganti alamat webhook menjadi `https://crm.junso.id/webhooks/tiktok`, dan Redirect URI menjadi `https://crm.junso.id/channels/tiktok/callback`.
3. TikTok Content: Redirect URI menjadi `https://crm.junso.id/settings/tiktok-content/callback`.
4. Pengaturan bridge di toko junso.id: ganti alamat CRM dari link ngrok menjadi `https://crm.junso.id/webhooks/junso`.
5. Saat Shopee disambungkan nanti, pakai `https://crm.junso.id/webhooks/shopee` dan `https://crm.junso.id/channels/shopee/callback`.
6. Login sebagai Administrator, buka **Monitor Token dan AI**, pastikan TikTok, Website, dan AI terhubung.

## Update kode berikutnya

1. Di laptop: buat backup lengkap dari server dulu, lalu jalankan `scripts\buat-paket-hostinger.ps1`.
2. File manager: unggah zip baru ke `domains/junso.id/crm-app`, lalu **Extract** dan pilih timpa. File `.env` dan data di server tidak ikut tertimpa karena tidak ada di dalam paket.
3. Lewat SSH:

    ```bash
    cd ~/domains/junso.id/crm-app
    php artisan down
    composer2 install --no-dev --optimize-autoloader
    php artisan migrate --force
    php artisan optimize
    php artisan up
    ```

## Backup rutin di paket Single

Paket Single tidak menyertakan backup otomatis Hostinger. CRM tetap membuat backup database setiap hari pukul 02.30 WIB, tetapi file itu ada di server yang sama. Seminggu sekali, buka **Backup Data**, unduh satu backup lengkap, lalu simpan di Google Drive atau flashdisk.
