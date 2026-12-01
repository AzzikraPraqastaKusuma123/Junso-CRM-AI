# STEP.md — Tracker Progress Junso E-Commerce

Tracker pengerjaan per-fitur. Centang `[x]` saat selesai & terverifikasi
(jalan + test lulus + `pint` bersih). Urutan mengikuti `docs/prd.md` §9 (timeline 20 hari).

Legend: `[ ]` belum · `[~]` sedang dikerjakan · `[x]` selesai
Status global terakhir diperbarui: **21/06/2026** — ±95% scope. Fase 1–6 SELESAI,
Fase 7 (kode & dokumentasi rilis) SIAP. Sisa murni go-live: eksekusi deploy ke
server produksi, QA visual desktop/mobile, demo end-to-end, dan input klien
(API key Biteship + data origin gudang, foto produk, konten halaman statis).
207 tes lulus · PHPStan 0 error · Pint/TSC/ESLint bersih · build sukses (verifikasi ulang 23/06).

---

## FASE 1 — Fondasi (Hari 1–2) ✅ SELESAI

- [x] Starter kit Laravel 13 + React 19 + Inertia v3 + Fortify (auth, 2FA, passkey)
- [x] Theming Junso (navy, radius 0, dark mode mati) — `resources/css/app.css`
- [x] 10 migration domain (categories, products, variants, addresses, carts, orders,
      payment_proofs, point_transactions, settings, is_admin)
- [x] 13 Model + 3 Enum (`OrderStatus`, `PaymentProofStatus`, `PointTransactionType`)
- [x] `ProductSeeder` (5 produk Junso) + admin awal
- [x] Middleware `admin` + route `/admin` terkunci

## FASE 2 — Storefront (Hari 3–7) ✅ SELESAI

- [x] Home (`pages/shop/home.tsx`) — hero, lineup, filosofi, 3 steps, CTA Club
- [x] Katalog/Shop (`pages/shop/catalog.tsx`) + filter kategori
- [x] **Katalog: search + sort + paginasi (18/06):** pencarian (nama/tagline, `q`),
      pengurutan (`sort`: terbaru/nama/termurah/termahal — harga via subquery varian
      default), paginasi 12/hal (`paginate()->withQueryString()`, `through()` jaga shape
      ProductCardResource). Kategori+search+sort saling dipertahankan. Test: `StorefrontTest`
      (+3: search, sort harga, paginasi). Catatan: search/sort di luar PRD (PRD hanya "filter
      kategori sederhana") — tambahan penyempurnaan.
- [x] Detail produk (`pages/shop/product-detail.tsx`) — qty, add to cart, stok habis
- [x] Cart drawer + halaman (`pages/shop/cart.tsx`) — ubah qty, hapus, subtotal
- [x] `CartService` — guest (session) + member (DB) + merge saat login + stock guard
- [x] Komponen `components/store/*` (9 komponen)
- [x] Tests: `CartTest`, `StorefrontTest`

---

## FASE 3 — Checkout & Pengiriman (Hari 14–17, dimajukan) ⬅️ BERIKUTNYA

> Jalur kritis acceptance #1. Kerjakan ini dulu sebelum admin.

### 3a. Integrasi Lion Parcel (shipping) ✅ SELESAI (13/06)
- [x] `LionParcelClient implements ShippingProviderInterface` — HTTP client terisolasi
      (file: `app/Services/Shipping/LionParcelClient.php`, timeout+retry+error ramah)
- [x] `config/services.php` slot kredensial + `driver` (http/fake) + `.env.example`
- [x] `ShippingService` — berat tertagih (bulat 1kg), origin dari Pengaturan,
      `ratesFor()`, `rateForService()`, `qualifiesForFreeFirstOrder()`
- [x] Logika **gratis ongkir order pertama** (toggle dari settings)
- [x] `FakeShippingProvider` untuk dev/demo + test (binding auto saat tanpa API key)
- [x] `ShippingException` (pesan ramah: origin belum diatur / ongkir tak tersedia)
- [x] Test: `ShippingServiceTest` (8 test lulus)
- [ ] ⚠️ Verifikasi bentuk endpoint/payload `LionParcelClient` ke dokumen API asli
      saat kredensial klien tiba (pertanyaan terbuka #8)

### 3d. Pindah ke AGREGATOR — Biteship (keputusan 16/06/2026) 🚧 SCAFFOLD SELESAI
> Keputusan klien: pengiriman pakai **agregator Biteship** (multi-kurir: JNE, J&T,
> SiCepat, Lion Parcel, AnterAja, dll), bukan integrasi Lion Parcel langsung.
> Menggeser asumsi PRD §6 (single courier) → multi-kurir. `LionParcelClient` tetap
> ada sebagai referensi/cadangan; provider aktif jadi Biteship via `driver`.
- [x] `BiteshipClient implements ShippingProviderInterface` — `getRates()` (POST /v1/rates/couriers),
      `createShipment()` → resi/AWB (POST /v1/orders), `track()` (GET /v1/trackings/{id}).
      Kode layanan multi-kurir format `"courier:service"` (mis. `jne:reg`).
- [x] `config/services.php`: slot `biteship` (key, base_url, couriers, timeout, shipper) +
      `services.shipping.driver` (`SHIPPING_DRIVER`) + `.env.example`
- [x] Binding provider di `AppServiceProvider` via `match` driver (biteship/lionparcel/fake)
- [x] Pengaturan admin: **Cara serah paket** (pickup/drop-off) default toko-wide
      (`shipping_delivery_type`, SettingsService + halaman Pengaturan), dipakai
      `BiteshipClient::createShipment` via field resmi `origin_collection_method`
      (`pickup`/`drop_off`) — sudah dicocokkan ke docs 17/06
- [x] Test: `BiteshipClientTest` (8, mock HTTP) + `AdminSettingTest` (+2) —
      rates, createShipment, fallback, track, binding, pickup/dropoff
- [x] **Kredensial & opsi Biteship di Pengaturan admin** (bukan lagi hanya `.env`):
      API key (field plaintext + tombol show/hide), kurir aktif, kontak pengirim,
      `origin_area_id`. Driver auto-switch ke biteship saat API key terisi.
      Origin order kini ambil dari Pengaturan (bug origin = postal tujuan diperbaiki).
- [x] Test: `AdminSettingTest` (+2) — kredensial tersimpan, provider auto jadi Biteship saat key diisi
- [ ] Checkout: QA tampilan opsi lintas-kurir (kode generik sudah meneruskan label+ongkir,
      perlu cek visual pengelompokan banyak kurir)
- [x] Bersihkan sisa copy "Lion Parcel" pasca-peralihan: tombol admin "Buat Resi",
      email pengiriman generik (sebut resi, bukan kurir), default `shipping_provider`
      + `OrderService` → `biteship`
- [x] Countdown batas bayar **hidup** (berdetak/detik) di halaman konfirmasi pesanan
- [x] Webhook status Biteship → update status pengiriman otomatis (18/06). Endpoint publik
      `POST /webhooks/biteship` (CSRF dikecualikan di bootstrap/app.php, diamankan token
      rahasia `services.biteship.webhook_token` via `hash_equals`, fail-closed bila token
      kosong). Simpan status kurir mentah (`orders.shipping_status` + `_updated_at`, tampil
      di detail pesanan admin); status `delivered` pada pesanan "dikirim" → auto `complete()`
      (poin masuk, idempoten). Logika di `OrderManagementService::applyShippingStatus`.
      Cari order via reference_id (order_number) → courier_tracking_id → waybill_id.
      Test `BiteshipWebhookTest` (8). Token webhook diisi dari **Pengaturan admin**
      (SecretField di section Pengiriman, `biteship_webhook_token`, fallback config/env);
      controller baca via `SettingsService`. Butuh saat go-live: isi token di Pengaturan +
      daftarkan URL `<domain>/webhooks/biteship` di dashboard Biteship.
- [x] **`.env` dirampingkan jadi infra-only (18/06):** SEMUA kredensial/opsi toko
      (Biteship + token webhook, rekening, gudang asal, WhatsApp, GA4/Pixel, SMTP) kini
      hanya via Pengaturan admin (SettingsService→config fallback tetap ada). `.env` +
      `.env.example` + `docs/deployment/.env.production.example` + DEPLOY/GO-LIVE diselaraskan.
- [x] **Payload `BiteshipClient` dicocokkan ke dokumentasi resmi (17/06):** auth header
      tanpa Bearer (✓), rates `/v1/rates/couriers` (✓). Buat resi `/v1/orders`: tambah
      field origin WAJIB (`origin_contact_name/phone`, `origin_address` dari Pengaturan),
      pickup/drop-off pindah ke `origin_collection_method`. Tracking pakai
      `courier.tracking_id` (≠ nomor resi): kolom baru `orders.shipping_tracking_id`
      disimpan saat buat resi, `track()` memakainya. Interface `createShipment` kini
      kembalikan `{waybill, tracking_id}`. Test `BiteshipClientTest` diperbarui.
- [x] **Cek saldo Biteship di Pengaturan admin:** `BiteshipClient::getBalance()` via
      `GET /v1/wallets` (tidak terdokumentasi publik tapi jalan di live; gagal → null
      aman), endpoint `admin/settings/biteship-balance`, tombol "Cek Saldo" di section
      Pengiriman + peringatan merah bila saldo ≤ 0. Test `AdminSettingTest` (+2).
- [ ] ⚠️ Sisa verifikasi ke akun asli saat API key tiba: penerbitan resi langsung vs
      lewat webhook untuk sebagian kurir
- [ ] ⚠️ Butuh dari klien (kini semua diisi via Pengaturan admin, tanpa edit `.env`/deploy):
      API key Biteship, daftar kurir, data origin (alamat/kode pos/area_id), kontak pengirim.
      Pickup vs drop-off juga sudah di Pengaturan.

### 3b. Checkout ✅ SELESAI (13/06)
- [x] `CheckoutController` (index/store/storeAddress/confirmation) + routes `auth`
- [x] Halaman `pages/shop/checkout.tsx` — pilih/ tambah alamat, layanan+ongkir, ringkasan dinamis
- [x] `CheckoutService` — rakit props halaman + place order (hitung ulang server)
- [x] `OrderService::placeFromCart()` — Order+OrderItem snapshot, kunci & kurangi stok
      (transaksi), nomor `JNS-YYYYMMDD-XXXX`, batas bayar dari Pengaturan
- [x] `MembershipService::discountFor()` — harga khusus >ambang (10%/2jt default)
- [x] `StoreCheckoutRequest` + `StoreAddressRequest` (alamat inline; CRUD penuh → Fase 4)
- [x] Gratis ongkir pesanan pertama tergabung di ringkasan
- [x] Halaman `pages/shop/order-confirmation.tsx` (rekap + instruksi bayar + deadline)
- [x] Tombol Checkout di cart → arahkan login bila guest, ke checkout bila login
- [x] Test: `CheckoutTest` (9 test: guest, cart kosong, gratis ongkir, ongkir ditagih,
      diskon member, alamat user lain ditolak, layanan invalid, alamat inline)
- [x] CartService: `quantities()`, `totalWeightGrams()`, `clear()`
- [x] config/store.php: origin postal placeholder `13740` untuk demo ongkir

### 3c. Pembayaran transfer manual ✅ SELESAI (13/06)
- [x] Instruksi pembayaran di halaman konfirmasi — rekening tujuan + batas bayar
- [x] `PaymentProofService` — upload privat ke `storage/app/private/payment-proofs`,
      pesanan → `menunggu_verifikasi`
- [x] `UploadPaymentProofRequest` (jpg/png/webp/pdf, maks 5MB) + `PaymentController`
      + route `payment.proof.store` ber-auth (owner check)
- [x] Form upload bukti + status (pending/ditolak→re-upload) di order-confirmation
- [x] `CancelExpiredOrders` command + jadwal tiap 15 menit (`routes/console.php`) —
      batalkan `menunggu_pembayaran` lewat batas & kembalikan stok (transaksi+lock)
- [x] Test: `PaymentProofTest` (6) + `CancelExpiredOrdersTest` (3)

> ✅ **Jalur acceptance #1 (sisi pembeli) lengkap**: register → cart → checkout +
> ongkir → buat pesanan → upload bukti. Sisa untuk demo penuh: verifikasi admin
> + buat resi (Fase 5) dan notifikasi email (Fase 6).

---

## FASE 4 — Akun Pelanggan & Junso Club (Hari 14–17) ✅ SELESAI (13/06)

- [x] `pages/account/orders.tsx` — riwayat pesanan + status + paginasi
      (`Account/OrderController`, prefix `/akun`, layout storefront)
- [x] `pages/account/order-detail.tsx` — detail, timeline, **tracking resi**
      (`ShippingService::track`), CTA bayar bila menunggu pembayaran
- [x] **Batal pesanan oleh pelanggan (18/06):** tombol "Batalkan Pesanan" di detail
      (hanya saat `menunggu_pembayaran`, sebelum upload bukti), route
      `account.orders.cancel` (owner-check 403). Logika batal + restore stok
      dipindah ke `OrderManagementService::cancel($order,$reason,$allowedFrom)`
      (lock + transaksi, aman dari balapan) — dipakai bersama `CancelExpiredOrders`.
      Test: `AccountTest` (+3: batal+stok kembali, tolak pesanan orang lain, status diproses tak bisa).
- [x] `pages/account/addresses.tsx` — CRUD alamat penuh (tambah/ubah/hapus/
      set utama, auto-pindah default saat hapus) (`Account/AddressController`)
- [x] `pages/account/points.tsx` — saldo + riwayat poin (`Account/PointController`)
- [x] `MembershipService` — engine poin & harga khusus (sudah dari Fase 3/5);
      tambah `balance()` & `rupiahPerPoint()`
- [x] Poin bertambah saat pesanan **selesai** (sejak Fase 5)
- [x] `pages/club/index.tsx` — kartu navy "Join The Club", benefit dinamis dari
      Pengaturan, status+poin untuk member, CTA daftar untuk guest (`ClubController`)
- [x] Nav storefront: tambah "Club", link "Akun" → riwayat pesanan; `AccountNav` tabs
- [x] Test: `AccountTest` (10) + `ClubTest` (2)
- [x] **Konsolidasi area akun (revisi pasca-review):** Profil, Keamanan (password
      + 2FA), dan Logout dipindah ke area `/akun` bergaya toko (`AccountNav` tab).
      Halaman `/dashboard` generic dihapus → redirect ke `/akun/pesanan`.
      Login mengarah ke beranda; dark mode & passkey dihapus total.

---

## FASE 5 — Admin (Hari 8–13) ✅ SELESAI (13/06)

> Seluruh 6 modul admin selesai: Dashboard, Produk, Pesanan, Member, Laporan,
> Pengaturan. 47 test admin, semua lulus.

- [x] **Shell admin** — `AdminLayout` + `AdminSidebar`, daftar di `app.tsx`
      (`admin/*`), flash sukses via shared props
- [x] **Dashboard** — data nyata: pesanan baru hari ini, menunggu verifikasi,
      omzet & jumlah pesanan bulan ini, produk terlaris 30 hari
      (`Admin/DashboardController`)
- [x] **Pesanan** — daftar+filter status+paginasi; detail: lihat bukti (file
      privat), terima/tolak (alasan), buat resi Lion Parcel, tandai selesai
      (`Admin/OrderController` + `OrderManagementService`)
- [x] Poin diberikan saat pesanan selesai (`MembershipService::awardPointsForOrder`,
      idempoten) — earn engine bagian dari Fase 4 sudah tercakup di sini
- [x] Test: `AdminOrderTest` (9) — termasuk transisi tidak valid & guard 404 non-admin
- [x] **Produk** — CRUD lengkap + multi-varian (add/edit/remove, varian utama) +
      stok + foto (upload/hapus, disk publik) (`admin/products/*`,
      `ProductService`, `SaveProductRequest`, halaman `index` + `form` create/edit)
- [x] Slug otomatis & unik; SKU unik per varian; hapus produk (cascade aman)
- [x] Test: `AdminProductTest` (10)
- [x] **Pengaturan** — rekening bank, alamat+kode pos gudang, batas bayar,
      auto-selesai, toggle gratis ongkir, earn-rate poin, ambang & % diskon
      member, nomor WA (`SettingsService` sumber tunggal config↔Setting,
      `Admin/SettingController`, `UpdateSettingsRequest`, halaman settings)
- [x] Bank (konfirmasi pesanan) & nomor WA (shared props) kini baca Setting override
- [x] Test: `AdminSettingTest` (7) — termasuk dampak ke diskon/ongkir & checkbox off
- [x] **Member** — daftar (jumlah pesanan + saldo poin), detail (profil,
      riwayat pesanan, riwayat poin), penyesuaian poin manual ±dengan alasan
      (`Admin/MemberController`, `MembershipService::balance/adjust`,
      `AdjustPointsRequest`, halaman index + show)
- [x] Test: `AdminMemberTest` (8) — tambah/kurang poin, validasi nol/alasan, saldo
- [x] **Laporan** — filter rentang tanggal, ringkasan (jumlah pesanan dibayar +
      omzet), produk terlaris, export CSV (`ReportService`, `Admin/ReportController`,
      halaman reports). "Penjualan" = pesanan diproses/dikirim/selesai.
- [x] Test: `AdminReportTest` (5) — ringkasan rentang, terlaris, export CSV

> ✅ **Acceptance #1 (alur pesanan utuh) kini bisa didemokan**: register → cart →
> checkout+ongkir → bayar+upload bukti → admin verifikasi → admin buat resi →
> status & tracking → admin tandai selesai → poin masuk. Sisa: notifikasi email (Fase 6).

---

## FASE 6 — Notifikasi, Halaman Statis & SEO (Hari 18–19) ✅ SELESAI (13/06)

- [x] Email: pesanan dibuat (+ instruksi bayar) & notif admin (`OrderCreatedMail`,
      `AdminNewOrderMail`) — via `OrderNotifier`, dikirim setelah transaksi commit
- [x] Email: pembayaran terverifikasi (`PaymentVerifiedMail`) & ditolak +alasan
      (`PaymentRejectedMail`)
- [x] Email: pesanan dikirim + nomor resi (`OrderShippedMail`)
- [x] Template email Blade: header navy + ringkasan (`components/mail/layout`,
      `mail/orders/*`); semua `ShouldQueue`
- [x] Tombol WhatsApp CS mengambang (sudah sejak Fase 2)
- [x] Halaman statis: Tentang, Kontak, Privasi, S&K, Pengiriman/Pengembalian
      (`PageController` + `static/page`, link di footer) — konten placeholder
- [x] SEO: `sitemap.xml` (home, shop, club, statis, produk aktif), meta description
      per halaman, slug bersih
- [x] Slot GA4 + Meta Pixel (`partials/analytics.blade.php`, render bila ID diisi)
- [x] **Halaman error ber-branding (18/06):** `resources/views/errors/{404,403,419,429,500,503}`
      + `errors/layout.blade.php` self-contained (CSS inline, tanpa Vite/DB → tetap tampil
      saat error 500). Gaya design-system: navy #09103a, putih, radius 0, judul Cormorant.
- [x] Test: `OrderMailTest` (4), `StaticPageTest` (3), `ErrorPageTest` (1)

---

## FASE 7 — Testing, Deploy, Handover (Hari 18–20)

- [x] Testing menyeluruh: 137 test lulus · Pint · PHPStan 0 error · TSC · ESLint · build
- [x] Cek kompatibilitas MySQL 5.7 vs 8 (migrasi aman, tanpa fitur khusus)
- [x] Audit keamanan (SQLi/XSS/IDOR/dll — tak ada celah) + security headers & CSP
- [x] **Dokumentasi deploy & handover** di `docs/deployment/`:
      `DEPLOY.md`, `.env.production.example`, `GO-LIVE-CHECKLIST.md`, `HANDOVER.md`
- [ ] Eksekusi deploy ke server produksi (oleh vendor saat server siap)
- [ ] Demo alur utuh end-to-end di produksi (acceptance #1) — pakai checklist §G
- [ ] QA visual desktop & mobile di browser produksi (acceptance #4)

> Catatan: kode & dokumentasi rilis SIAP. Eksekusi deploy menunggu server +
> data klien (lihat `GO-LIVE-CHECKLIST.md`).

---

## Catatan teknis (jangan lupa)

- Uang = **integer rupiah**, format via `formatRupiah()` frontend.
- Berat **gram** (int), dimensi **cm** (decimal 1).
- Skema support **multi-varian** — jangan hardcode single-variant di cart/order.
- Logika commerce **generik** (tanpa "Junso") — brand hanya di seeder/CSS/`config/store.php`.
- Konflik asumsi → `docs/business-rules.md` menang.
- Update `updatelog.txt` tiap sesi yang berdampak ke klien.
- **PERTANYAAN TERBUKA** di business-rules: bangun pakai default yang bisa diubah
  dari Pengaturan admin, jangan finalisasi sebelum terjawab.