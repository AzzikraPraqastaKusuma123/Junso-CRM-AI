# Panduan Deploy — Junso E-Commerce

Panduan teknis merilis aplikasi ke server produksi. Asumsi: server Linux
(Ubuntu/Debian) dengan akses SSH.

---

## 1. Kebutuhan server

| Komponen | Versi | Catatan |
|---|---|---|
| PHP | **8.3+** | ekstensi: `bcmath, ctype, curl, dom, fileinfo, gd, mbstring, openssl, pdo_mysql, tokenizer, xml, zip, intl` |
| Composer | 2.x | manajer paket PHP |
| MySQL | **8.0** | atau MariaDB 10.6+ |
| Node.js | **20+** | hanya untuk `npm run build` (boleh di mesin lain lalu upload `public/build`) |
| Web server | Nginx / Apache | document root: `public/` |
| Supervisor | — | untuk menjaga queue worker tetap hidup |

Aktifkan **OPcache** PHP di produksi untuk performa.

---

## 2. Ambil kode & dependensi

```bash
# di server, folder mis. /var/www/junso
git clone <repo-url> .

# dependensi PHP (mode produksi — tanpa dev)
composer install --no-dev --optimize-autoloader

# dependensi & build aset frontend
npm ci
npm run build
```

> `npm run build` menghasilkan `public/build`. Jika server produksi tidak punya
> Node, jalankan build di mesin lokal lalu unggah folder `public/build`.

---

## 3. Konfigurasi environment

```bash
cp docs/deployment/.env.production.example .env
php artisan key:generate          # isi APP_KEY
nano .env                         # isi nilai sesuai server (lihat file template)
```

Pastikan minimal terisi: `APP_ENV=production`, `APP_URL` (https), dan kredensial
`DB_*`. Itu saja yang wajib di `.env`. Seluruh kredensial & opsi toko (pengiriman
Biteship + token webhook, rekening, gudang asal, WhatsApp, Analytics, SMTP email)
diisi dari Pengaturan admin (`/admin/settings`) setelah login — lihat komentar di
`.env.production.example`.

---

## 4. Database

```bash
php artisan migrate --force          # jalankan migrasi (--force wajib di prod)
php artisan db:seed --force          # seed kategori + 5 produk Junso + 1 admin
```

> Seeder membuat akun admin `admin@junso.id`. **Password diambil dari
> `SEED_ADMIN_PASSWORD`** — set nilai kuat di `.env` SEBELUM seed, atau ganti
> password setelahnya lewat panel.

Kompatibilitas: skema teruji untuk MySQL 8 dan 5.7 (tidak memakai window
function/CTE/generated column).

---

## 5. Storage (foto produk & bukti bayar)

```bash
php artisan storage:link             # symlink public/storage -> storage/app/public
```

- Foto produk: `storage/app/public/products` (publik, lewat symlink)
- Bukti pembayaran: `storage/app/private/payment-proofs` (privat, hanya admin)

Pastikan folder bisa ditulis web server:

```bash
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

---

## 6. Optimasi produksi

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

> Setiap kali `.env` atau route berubah, ulangi cache (atau `php artisan
> optimize`). Untuk membersihkan: `php artisan optimize:clear`.

---

## 7. Queue worker (WAJIB — untuk email)

Email pesanan dikirim lewat **antrian** (`QUEUE_CONNECTION=database`). Tanpa
worker, email tidak akan terkirim. Jalankan worker yang dijaga Supervisor.

`/etc/supervisor/conf.d/junso-worker.conf`:

```ini
[program:junso-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/junso/artisan queue:work --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopwaitsecs=3600
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/junso/storage/logs/worker.log
```

```bash
supervisorctl reread && supervisorctl update && supervisorctl start junso-worker:*
```

> Setiap deploy ulang, restart worker: `php artisan queue:restart`.

---

## 8. Scheduler / Cron (WAJIB — otomatisasi pesanan)

Dua tugas terjadwal:
- `orders:cancel-expired` — batalkan pesanan lewat batas bayar & kembalikan stok (tiap 15 menit)
- `orders:auto-complete` — selesaikan pesanan terkirim setelah N hari & beri poin (harian)

Tambahkan SATU baris cron (Laravel mengatur sisanya):

```bash
crontab -e -u www-data
```
```cron
* * * * * cd /var/www/junso && php artisan schedule:run >> /dev/null 2>&1
```

---

## 9. Web server (contoh Nginx)

```nginx
server {
    listen 443 ssl http2;
    server_name junso.id www.junso.id;
    root /var/www/junso/public;

    ssl_certificate     /etc/letsencrypt/live/junso.id/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/junso.id/privkey.pem;

    index index.php;
    charset utf-8;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* { deny all; }
    client_max_body_size 8M;   # cukup untuk upload bukti bayar (maks 5MB)
}

# redirect http -> https
server {
    listen 80;
    server_name junso.id www.junso.id;
    return 301 https://$host$request_uri;
}
```

Pasang sertifikat HTTPS (mis. Let's Encrypt/Certbot). Header keamanan & CSP
sudah dipasang aplikasi (CSP otomatis aktif saat `APP_ENV=production`).

---

## 10. Deploy ulang (update berikutnya)

```bash
cd /var/www/junso
php artisan down                      # mode maintenance (opsional)
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize                  # cache config/route/view
php artisan queue:restart             # muat ulang worker
php artisan up
```

---

## 11. Verifikasi pasca-deploy

Lihat [`GO-LIVE-CHECKLIST.md`](GO-LIVE-CHECKLIST.md).
