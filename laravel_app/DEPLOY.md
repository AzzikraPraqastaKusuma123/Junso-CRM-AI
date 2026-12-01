# Panduan Deploy — Junso (junso.id)

Hosting: **Hostinger shared** (akses **FTP saja**, ada hPanel). Tanpa SSH, tanpa Node/Composer di server.
Aplikasi: Laravel 13 + Inertia/React.

> Kredensial (FTP, DB) ada di `../deploycred.md` dan `.deploy.env` (keduanya **tidak** di-commit).

---

## 1. Cara update aplikasi (rutin)

Semua lewat **`./deploy.sh`** dari folder ini (jalan di laptop, bukan server):

| Kamu ubah | Perintah |
|---|---|
| Kode PHP / tampilan React / template email | `./deploy.sh` |
| + ada migration baru | `./deploy.sh --migrate` |
| + tambah/update package composer | `./deploy.sh --vendor` |
| gabungan | `./deploy.sh --vendor --migrate` |

Yang terjadi:
- `npm run build` → **di laptop**, hasilnya (`public/build`) diupload ke `public_html/build`.
- Kode diupload ke `laravel_app/` (hanya file yang berubah, via `lftp --only-newer`).
- `--migrate`: upload script PHP sekali-pakai berkunci acak → dipicu via HTTP → jalankan `migrate` → script dihapus.
- `--vendor`: `composer install --no-dev` di folder sementara → upload `vendor/`.

**Tidak pernah ditimpa di server:** `.env`, `storage/` (log + gambar upload), `vendor/` (kecuali `--vendor`).

Kredensial FTP dibaca dari `.deploy.env` (gitignored). Butuh `lftp` (`brew install lftp`).

---

## 2. Struktur di server

> **Sejak 01/07/2026**: posisi ditukar — aplikasi jadi domain utama, landing
> statis pindah ke subdomain. Sebelumnya kebalikannya (app di `shop.`, landing
> di root). Arsip lokal landing lama ada di `archive/landing-junso.id-2026-07-01/` (repo).

```
domains/junso.id/public_html/
├── index.php        doc-root domain utama junso.id = isi folder public/ Laravel
│                    diarahkan ke ./laravel_app + usePublicPath(__DIR__)
├── .htaccess        rewrite ke index.php + kompresi gzip + cache aset 1 tahun
├── build/           aset hasil npm build
├── storage/         file publik (gambar produk/logo) — lihat §5
├── laravel_app/     inti Laravel (app, vendor, .env) — dilindungi .htaccess "Require all denied"
└── _shop_landing_static/   doc-root subdomain shop.junso.id = landing page statis (HTML)
```

> **PENTING:** `index.php` dan `.htaccess` di root (dua file di atas) **TIDAK**
> ikut ter-upload otomatis oleh `deploy.sh` (folder `public/` sengaja
> di-exclude dari sync kode — lihat §1). Kalau mengubah `public/.htaccess` di
> repo, upload manual via FTP ke `public_html/.htaccess`.

---

## 3. Syarat server (penting)

- **PHP 8.4** (Laravel 13 menarik Symfony 8 yang butuh ≥ 8.4.1). Diatur global di hPanel. **Jangan turunkan ke 8.3.**
- **Cron scheduler** — wajib agar auto-cancel order nunggak / auto-complete / expire membership jalan.

### Setup cron (hPanel → Advanced → Cron Jobs), tiap menit `* * * * *`:
```
php /home/u142874782/domains/junso.id/public_html/laravel_app/artisan schedule:run
```
Output normal: `INFO No scheduled commands are ready to run.` (wajar tiap menit).

- **Queue**: `QUEUE_CONNECTION=sync` → tidak butuh worker terpisah.

---

## 4. Konfigurasi (.env produksi)

`.env` ada di `laravel_app/.env` (di luar jangkauan publik). Poin kunci:
- `APP_ENV=production`, `APP_DEBUG=false`
- `SESSION_DRIVER=file`, `CACHE_STORE=file`, `QUEUE_CONNECTION=sync` (cocok untuk shared hosting)
- `PUBLIC_DISK_IN_WEBROOT=true` (lihat §5)

Kredensial toko (Biteship, rekening, WhatsApp, **SMTP email**, GA/Pixel) **TIDAK** di `.env` — diisi dari
**panel admin → Pengaturan** (tersimpan di tabel `settings` di DB). SMTP otomatis aktif saat `mail_host` terisi.

Mengubah `.env`: edit langsung via FTP di `laravel_app/.env` (file kecil).

---

## 5. Upload gambar / storage (tanpa symlink)

Hostinger mematikan fungsi `symlink()`, jadi `php artisan storage:link` tidak bisa. Solusinya:
disk `public` di `config/filesystems.php` dibuat kondisional —

- **Lokal** (`PUBLIC_DISK_IN_WEBROOT=false`): file ke `storage/app/public`, diakses via symlink biasa (`php artisan storage:link`).
- **Server** (`PUBLIC_DISK_IN_WEBROOT=true`): file ditulis langsung ke `public_html/storage` (folder web), tanpa symlink.

DB hanya menyimpan path relatif, jadi kode sama di kedua environment. `deploy.sh` tidak menyentuh `storage/`,
sehingga gambar yang diupload admin di server tidak hilang saat deploy.

---

## 6. Login admin

`https://junso.id/login` — dua akun admin (password lihat `../deploycred.md`):
- `admin@junso.id` (dibuat seeder)
- `admin@gmail.com`

**Ganti password sebelum go-live** via Akun → Keamanan (atau fitur "Lupa password").

---

## 7. Troubleshooting

- **Layar 500 / blank**: lihat `laravel_app/storage/logs/laravel.log` via FTP. Untuk detail, set sementara
  `APP_DEBUG=true` di `.env`, cek, lalu kembalikan ke `false`.
- **Gambar 404**: pastikan folder `public_html/storage` ada & `PUBLIC_DISK_IN_WEBROOT=true`.
- **Email tak terkirim**: cek SMTP di panel admin → Pengaturan (host/port/user/password `customercare@junso.id`).
- **Cron error versi PHP**: ganti `php` pada perintah cron dengan path eksplisit PHP 8.4.
- **Menjalankan artisan one-off**: lewat Cron Job hPanel, atau script PHP sekali-pakai yang boot console kernel
  (pola `deploy.sh --migrate`). Selalu **hapus** script sementara dari `public_html/` (root) setelah dipakai (jangan taruh rahasia di sana — itu web-served).
