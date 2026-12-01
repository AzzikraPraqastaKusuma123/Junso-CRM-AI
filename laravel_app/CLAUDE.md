# CLAUDE.md — Junso E-Commerce

Proyek: Website e-commerce Junso (PT Prima Indah Esthera) — skincare pria.
Vendor: Tabikpun.dev (Dwi Aji Cahyono). Timeline: 20 hari kerja.

Tujuan ganda proyek ini:
1. Toko online Junso yang siap berjualan (lihat `docs/prd.md`).
2. Menjadi **base e-commerce reusable** untuk proyek berikutnya — pisahkan logika
   commerce generik dari hal spesifik Junso (lihat bagian "Reusability").

## Stack (TERKUNCI — jangan upgrade major tanpa persetujuan)

- PHP **8.3+** · Laravel **^13.0** (latest 13.15.x, rilis Maret 2026)
- Inertia: **v3** (`inertiajs/inertia-laravel ^3.0` + `@inertiajs/react ^3.0`)
  - PENYESUAIAN 12/06/2026: starter kit resmi Laravel 13 sudah mengirim
    Inertia v3 STABIL (bukan beta lagi) + Fortify + Wayfinder. Downgrade ke
    v2 akan merusak scaffolding auth — kita ikut v3 bawaan kit.
- React **^19** · Vite + `laravel-vite-plugin` + `@vitejs/plugin-react`
- Tailwind CSS **^4.3** — konfigurasi CSS-first via `@theme` di `resources/css/app.css`.
  TIDAK ada `tailwind.config.js` kecuali benar-benar diperlukan plugin.
- shadcn/ui (CLI terbaru) — komponen di `resources/js/components/ui/`.
  WAJIB mengikuti theming di `docs/design-system.md` (radius 0, primary navy).
- MySQL 8 · Laravel Pint (formatting)
  - PENYESUAIAN 12/06/2026: dev lokal memakai MySQL **MAMP** (port 8889,
    versi 5.7.39). Target produksi tetap MySQL 8 — jangan pakai fitur khusus
    8.x di migration/query tanpa cek kompatibilitas 5.7.
  - Testing: starter kit memakai **PHPUnit 12** (bukan Pest). Ikuti PHPUnit
    agar konsisten dengan test bawaan kit; `php artisan test` tetap jalan.
- Storage bukti pembayaran: privat di `storage/app/private/payment-proofs`,
  diakses admin via route ber-auth (business-rules §5 menang atas catatan lama)

## Dokumen acuan (baca sesuai kebutuhan task)

- `docs/prd.md` — scope, halaman, fitur, batasan. Sumber kebenaran SCOPE.
- `docs/business-rules.md` — aturan domain (order, poin, ongkir, pembayaran).
  Sumber kebenaran LOGIKA BISNIS. Jika ada konflik dengan asumsi, file ini menang.
- `docs/design-system.md` — warna, font, komponen. Sumber kebenaran TAMPILAN.
- `updatelog.txt` — log perubahan untuk klien. WAJIB diupdate (lihat bawah).

## Konvensi arsitektur

- Routes: `routes/web.php` (publik), `routes/admin.php` (prefix `/admin`,
  middleware `auth` + `admin` — alias `EnsureUserIsAdmin`, kolom `users.is_admin`).
  Auth routes disediakan **Fortify** (bawaan starter kit), tidak ada `routes/auth.php`.
- Controller tipis. Validasi via **FormRequest**. Logika domain via **Service class**:
  - `CartService`, `CheckoutService`, `OrderService`
  - `MembershipService` (poin, harga khusus)
  - `ShippingService` + `LionParcelClient` (HTTP client terisolasi, mudah di-mock)
  - `PaymentService` + `DokuClient` (pembayaran otomatis DOKU Checkout, via
    `PaymentGatewayInterface` — mirror pola shipping, keputusan klien 01/09/2026)
  - `MembershipApplicationService` (pendaftaran & aktivasi Skin Club) +
    `MembershipPaymentService` (iuran otomatis via DOKU, keputusan klien
    02/09/2026 — Order & Membership sama-sama implement `Payable`, satu
    `PaymentGatewayInterface` dipakai untuk keduanya)
  - `PaymentProofService` (upload & verifikasi bukti bayar — alur transfer
    manual lama, dipertahankan untuk pesanan/pendaftaran sebelum DOKU)
- Status pakai **PHP Enum** (`app/Enums/OrderStatus.php`, dst). Jangan magic string.
- **Uang disimpan sebagai integer rupiah** (tanpa desimal). Format tampilan
  via helper `formatRupiah()` di frontend (`Rp 279.000`).
- Berat disimpan **gram** (integer), dimensi **cm** (decimal 1 digit).
- Kode & identifier bahasa Inggris; teks UI bahasa Indonesia.
- Inertia pages: `resources/js/pages/` →
  `shop/` (Home, Catalog, ProductDetail, Cart, Checkout, OrderConfirmation),
  `account/` (Orders, OrderDetail, Addresses, Points), `club/`, `auth/`,
  `admin/` (Dashboard, Products, Orders, Members, Reports, Settings).
- Komponen toko reusable: `resources/js/components/store/`
  (ProductCard, PriceTag, QtyInput, OrderStatusStepper, SectionHeader, dll).

## Perintah umum

```bash
composer install && npm install
php artisan migrate:fresh --seed     # seeder produk Junso sudah berisi data real
npm run dev                          # vite dev
composer run dev                     # serve + queue + vite (starter kit L13)
./vendor/bin/pest                    # test
./vendor/bin/pint                    # format
npm run build                        # production build
```

## Definition of Done (setiap task)

1. Fitur jalan sesuai `docs/business-rules.md` dan tampil sesuai `docs/design-system.md`.
2. Tidak ada error di console browser & log Laravel.
3. `./vendor/bin/pint` bersih; test terkait lulus.
4. **`updatelog.txt` diupdate** jika perubahan terlihat/berdampak bagi klien.

## Aturan updatelog.txt (WAJIB)

Di akhir setiap sesi kerja yang menghasilkan perubahan bermakna, tambahkan entri
ke `updatelog.txt`. Format **ringkas** (lihat isi file sebagai contoh):

- Header tanggal `DD/MM/YYYY`, terbaru di PALING BAWAH (append). Lanjutkan
  penomoran bila tanggal yang sama sudah ada.
- **Satu poin = satu baris**, bernomor mulai 1 tiap tanggal. Bahasa Indonesia
  sederhana untuk klien non-teknis. Hindari istilah teknis (beri keterangan
  singkat dalam kurung bila perlu).
- JANGAN bertele-tele: tanpa judul per-entri, tanpa sub-bullet, tanpa blok
  aturan, tanpa garis pemisah. Catat hanya yang terlihat/berdampak bagi klien.

## Reusability (penting untuk masa depan)

- Logika commerce generik (cart, order, checkout, status, poin engine, shipping
  abstraction) ditulis TANPA menyebut "Junso" — nama brand, warna, copy, dan
  data produk hanya boleh hidup di: seeder, file `@theme` CSS, `config/store.php`,
  dan konten halaman statis.
- `LionParcelClient` implement interface `ShippingProviderInterface` agar provider
  lain bisa ditambahkan di proyek berikutnya.
- Skema produk mendukung varian (lihat business-rules) walau Junso saat ini
  1 varian per produk — JANGAN hardcode asumsi single-variant di logika cart/order.

## Larangan umum

- Jangan menambah fitur di luar `docs/prd.md` tanpa konfirmasi.
- Jangan pakai palet warna selain yang ada di design-system.
- Jangan memakai localStorage untuk cart user login (DB-backed; session untuk guest).
- Jangan commit kredensial. `.env.example` selalu sinkron dengan kebutuhan env baru.
