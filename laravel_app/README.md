# Junso E-Commerce

Website e-commerce **Junso** (PT Prima Indah Esthera) — skincare pria.
Dibangun sebagai base e-commerce reusable. Vendor: Tabikpun.dev.

## Stack

- PHP 8.3+ · Laravel 13 · Fortify (auth, 2FA, passkey)
- Inertia v3 · React 19 · TypeScript · Vite
- Tailwind CSS 4 (CSS-first `@theme`) · shadcn/ui
- MySQL 8 (dev: MAMP MySQL 5.7) · PHPUnit · Laravel Pint
- Pengiriman: agregator Biteship (multi-kurir)

## Menjalankan

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
php artisan migrate:fresh --seed   # seeder berisi data produk Junso
php artisan storage:link
composer run dev                   # serve + queue + vite
```

## Perintah umum

```bash
npm run dev        # vite dev
npm run build      # production build
php artisan test   # test (PHPUnit)
./vendor/bin/pint  # format PHP
```

## Dokumentasi proyek

- `CLAUDE.md` — panduan arsitektur & konvensi.
- `docs/prd.md` — scope & fitur.
- `docs/business-rules.md` — aturan domain (order, poin, ongkir, pembayaran).
- `docs/design-system.md` — warna, font, komponen.
- `updatelog.txt` — log perubahan untuk klien.

Proprietary — © PT Prima Indah Esthera.
