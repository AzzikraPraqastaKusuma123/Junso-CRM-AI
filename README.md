# Junso CRM AI — Omnichannel Hub, CRM (RFM) & AI

Hub terpusat untuk menyinkronkan produk, stok (termasuk bundle BOM & safety buffer), pesanan, dan profil pelanggan + segmentasi RFM & rekomendasi AI lintas **Website junso.id**, **Shopee**, dan **TikTok Shop**.

## Stack
- **Backend**: Laravel 13, PHP ^8.4, Inertia Laravel v3
- **Frontend**: React 19, TypeScript, Tailwind CSS v4, Lucide Icons, Vite 8
- **Integrasi**:
  - Website `junso.id` Bridge API (`/api/bridge/*` & inbound webhook `/webhooks/junso`) menggunakan **HMAC-SHA256** (`X-Bridge-Timestamp`, `X-Bridge-Signature`, anti-replay 300s)
  - Shopee Open Platform v2 (OAuth + sandbox fallback)
  - TikTok Shop Partner API v2 (canonical HMAC + sandbox fallback)
  - AI Insight Engine (`local` heuristik bawaan, `gemini`, atau `openai`)

## Setup & Menjalankan Lokal
```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
npm run build
php artisan serve --host=127.0.0.1 --port=8001
```

Akun awal hasil `DatabaseSeeder`:
- Email: `admin@junso.id`
- Password: nilai `SEED_ADMIN_PASSWORD` di `.env` (default lokal: `password`)

## Perintah Penting
- `php artisan crm:sync-all` — Tarik produk, profil pelanggan, & pesanan dari semua kanal aktif
- `php artisan crm:recalculate-rfm` — Hitung ulang segmen RFM seluruh pelanggan CRM
- `php artisan test` — Jalankan test suite PHPUnit
- `npx tsc --noEmit` — Validasi tipe TypeScript
