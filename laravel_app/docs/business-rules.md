# Business Rules — Junso E-Commerce

Sumber kebenaran logika domain. Jika kode/asumsi bertentangan dengan file ini,
file ini menang. Hal yang belum pasti ada di bagian **PERTANYAAN TERBUKA** —
bangun dengan default yang bisa diubah admin lewat halaman Pengaturan.

## 1. Produk & stok

- 5 produk awal (lihat `ProductSeeder`), kategori: Face Cleanser, Sunscreen,
  Acne Spot, Toner Serum, Hair Cream.
- Skema: `products` 1—N `product_variants`. Junso saat ini 1 varian default per
  produk, tapi cart/order SELALU mereferensikan `variant_id` (reusability).
- Field penting per varian: `sku`, `barcode`, `price` (int rupiah),
  `weight_grams` (int), `length_cm/width_cm/height_cm` (decimal), `stock` (int).
- Stok berkurang saat **pesanan dibuat** (reservasi), dikembalikan saat pesanan
  **dibatalkan/kedaluwarsa**. Tidak boleh checkout melebihi stok.
- Produk nonaktif (`is_active=false`) tersembunyi dari storefront tapi tetap
  tampil di riwayat pesanan lama.

## 2. Cart

- Guest: cart di session. Member: cart di DB. Saat login: merge (qty dijumlah,
  dibatasi stok).
- Qty min 1; ubah qty & hapus item dari drawer maupun halaman cart.
- Harga di cart selalu dihitung ulang dari DB saat checkout (jangan percaya
  harga yang tersimpan di cart).

## 3. Checkout & pesanan

- **Checkout wajib login** (poin, harga khusus, dan gratis-ongkir-order-pertama
  butuh identitas akun). Guest yang menekan checkout diarahkan login/daftar,
  cart ikut ter-merge.
- Langkah: alamat → pilih layanan Lion Parcel (ongkir realtime) → ringkasan →
  buat pesanan → halaman instruksi pembayaran.
- Ringkasan biaya: subtotal − diskon member (jika ada) − voucher (jika ada) + ongkir = total.
- Nomor pesanan format: `JNS-YYYYMMDD-XXXX` (urut harian).
- Snapshot disimpan di order item: nama produk, sku, harga saat beli
  (jangan join ke tabel produk untuk data historis).

### 3a. Voucher (keputusan klien 22-23/09/2026)

- Kode potongan **nominal tetap (Rp)**, dimasukkan pembeli di halaman checkout.
  Dibagikan klien ke partner. Dikelola admin di menu **Voucher**.
- Kode dikelompokkan per **batch**; aturan hidup di batch: nominal, minimal
  belanja, tanggal berlaku, aktif/nonaktif. Kolom partner per kode opsional.
- **Sekali pakai per kode** (bukan per akun): kode menempel ke satu pesanan
  saat pesanan dibuat (dikunci dalam transaksi, anti dipakai ganda).
- Pesanan **dibatalkan** (manual / lewat batas bayar) → kode **dilepas** dan
  bisa dipakai lagi. Snapshot `voucher_code` & `voucher_discount` tetap di pesanan.
- **Boleh digabung** dengan diskon member. Urutan: diskon member dulu, lalu
  voucher memotong sisanya.
- **Minimal belanja** dibandingkan ke subtotal produk sebelum diskon apa pun,
  tanpa ongkir.
- Voucher **hanya memotong produk**, tidak memotong ongkir. Bila nilai voucher >
  sisa subtotal, potongan mentok di sisa itu; sisa nilai voucher hangus.
- Tanggal berlaku: sah sampai 23.59 WIB pada tanggal itu (`store.timezone`).
- Kode dinormalisasi HURUF BESAR tanpa spasi. Kode diisi tapi tidak sah →
  pesanan ditolak dengan pesan error (beda dengan nomor member yang diam saja).
- Poin Junso Club tetap dihitung dari subtotal produk (tidak dikurangi voucher).
- Batch awal (23/09/2026): Partner 25rb (300 kode, tanpa minimal),
  Partner 50rb (200 kode, min. belanja Rp 500.000), Partner 100rb (50 kode,
  tanpa minimal). Excel klien menulis "10,000" untuk kolom 100rb, dan klien
  mengonfirmasi nilai yang benar Rp 100.000.

## 4. Status pesanan (Enum `OrderStatus`)

```
menunggu_pembayaran → menunggu_verifikasi → diproses → dikirim → selesai
        ↓ (timeout / dibatalkan)
     dibatalkan
```

- `menunggu_pembayaran`: dibuat saat checkout. Batas bayar **24 jam**
  (default, bisa diubah di Pengaturan). Lewat batas → auto-cancel via
  scheduler + stok dikembalikan.
- `menunggu_verifikasi`: setelah user upload bukti. Admin melihat gambar bukti →
  **Terima** (→ `diproses`) atau **Tolak** (→ kembali ke `menunggu_pembayaran`
  dengan alasan, batas waktu di-reset 24 jam).
- `diproses` → admin membuat resi Lion Parcel → otomatis `dikirim` + simpan
  `airwaybill_number`.
- `dikirim` → `selesai`: manual oleh admin ATAU otomatis 7 hari setelah kirim
  (default, bisa diubah). Poin diberikan saat `selesai`.
- `dibatalkan`: hanya dari `menunggu_pembayaran`/`menunggu_verifikasi`
  (oleh user sebelum upload, oleh admin, atau timeout).

## 5. Pembayaran (otomatis via DOKU Checkout — keputusan klien 01/09/2026)

- **Gateway**: DOKU Checkout (halaman pembayaran hosted DOKU — VA semua bank
  aktif, QRIS, kartu kredit, e-wallet dalam satu halaman). Menggantikan
  transfer manual + verifikasi admin untuk **pesanan baru**; TANPA COD.
- Halaman konfirmasi checkout menampilkan tombol "Bayar Sekarang" menuju
  halaman DOKU, plus countdown batas bayar (`payment_deadline_at`, sama
  seperti sebelumnya — dari Pengaturan, default 24 jam, dipakai auto-cancel).
  Sesi pembayaran DOKU dipakai ulang selama belum kedaluwarsa (tidak membuat
  sesi baru tiap reload halaman) — lihat `PaymentService::checkoutUrlFor()`.
- **Status berubah otomatis** lewat notifikasi/webhook server-to-server DOKU
  (`POST /webhooks/doku`, signature-verified — lihat `DokuClient`): begitu
  DOKU melaporkan `SUCCESS`, pesanan pindah `menunggu_pembayaran → diproses`
  **langsung** (skip `menunggu_verifikasi` — tidak ada lagi bukti manual untuk
  dicek admin). Halaman konfirmasi checkout ikut memperbarui diri sendiri
  (polling ringan) begitu status berubah.
- Redirect balik dari DOKU ke halaman kita (setelah bayar/batal di sisi DOKU)
  HANYA untuk tampilan — status sebenarnya selalu ditentukan webhook, bukan
  redirect (bisa lebih lambat/cepat dari notifikasi server-to-server).
- Kredensial (Client ID, Secret Key, mode sandbox/production) diisi admin
  lewat Pengaturan → Pembayaran, bukan `.env` (sama seperti Biteship). Kosong
  = pembayaran belum aktif, halaman checkout tampil pesan error + tombol
  coba lagi. Kanal pembayaran TIDAK dikonfigurasi manual — DOKU otomatis
  tampilkan kanal yang aktif di akun merchant (dites empiris 02/09/2026;
  daftar manual sebelumnya dihapus karena satu kanal salah/belum aktif bisa
  bikin seluruh sesi gagal dibuat).
- **Alur lama (transfer manual + upload bukti + verifikasi admin) TETAP ADA
  di kode** untuk pesanan yang sudah berjalan di alur itu sebelum fitur ini
  naik (`payment_gateway` kosong pada pesanan lama vs `doku` pada pesanan
  baru) — tidak lagi ditawarkan di checkout baru:
  - Halaman instruksi menampilkan: rekening tujuan (dari Pengaturan), nominal
    total persis, nomor pesanan sebagai berita transfer, countdown batas bayar.
  - Upload bukti: jpg/png/webp/pdf, maks 5 MB, disimpan privat
    (`storage/app/private/payment-proofs`), diakses admin via route ber-auth.
  - User boleh re-upload selama status `menunggu_pembayaran`/setelah ditolak.

## 6. Junso Club (membership)

- **Setiap akun terdaftar = member Junso Club** (tidak ada biaya/tier saat ini;
  skema siapkan kolom `tier` nullable untuk masa depan).
- **Poin**:
  - Earn: default **1 poin per Rp 10.000** dari subtotal produk (bukan ongkir),
    dibulatkan ke bawah. Rate dapat diubah di Pengaturan. [DEFAULT — konfirmasi]
  - Poin masuk saat pesanan `selesai`; dibatalkan tidak dapat poin.
  - Redeem: **belum aktif di fase ini** — saldo & riwayat poin tampil, tombol
    redeem disembunyikan. [Konfirmasi mekanisme redeem → fase 2 / Pengaturan]
  - Tabel `point_transactions`: earn/adjust/redeem, referensi order, catatan.
- **Harga khusus**: jika **subtotal produk dalam satu transaksi >
  Rp 2.000.000** → otomatis dapat **diskon member** atas subtotal.
  Default besaran: **10%** (dapat diubah di Pengaturan). [DEFAULT — konfirmasi]
  - Diskon dihitung sebelum ongkir; tampil sebagai baris "Diskon Member" di
    ringkasan & invoice.
  - Ambang (2 juta) juga dapat diubah di Pengaturan.

### 6a. Junso Skin Club — keanggotaan BERBAYAR (tier VIP) — keputusan klien 20/06/2026

- Tambahan di atas akun gratis: **opsional**. Akun gratis tetap dapat poin &
  harga khusus; belanja/checkout **tidak** mewajibkan keanggotaan berbayar.
- **Iuran default Rp 150.000 / 12 bulan** (dapat diubah di Pengaturan). Benefit:
  free facewash senilai Rp 279.000 (diberikan/dicatat **manual** oleh admin).
- **Promo ongkir facewash** (opsional, di Pengaturan): saat aktif, member isi
  alamat terstruktur & pilih kurir, ongkir dihitung asli (Biteship). Toggle
  terpisah **"ongkir facewash gratis"** menentukan siapa yang menanggung:
  aktif → ongkir ditanggung Junso (tidak ditambahkan ke total bayar member);
  nonaktif → ongkir ditambahkan ke total bayar seperti biasa. Dikunci per
  pendaftaran saat submit (`memberships.shipping_free`), tidak berubah
  retroaktif kalau admin ganti setting setelahnya.
- **Pembayaran otomatis via DOKU Checkout** (keputusan klien 02/09/2026, sama
  gateway & pola dengan §5 checkout produk — `MembershipPaymentService`,
  interface `Payable` dipakai bersama Order & Membership). Iuran (+ ongkir
  facewash bila promo aktif & tidak digratiskan) dikunci ke `memberships.fee`
  saat pendaftaran, ditagih via satu sesi DOKU (`invoice_number` format
  `MBR-XXXXXXXXXX`, endpoint webhook sama `/webhooks/doku`).
- **Alur**: pelanggan isi form (no. HP + alamat lengkap **wajib**; jenis kulit,
  tujuan kulit, ketertarikan, tanggal lahir **opsional**) → status `pending` →
  redirect ke halaman DOKU (tombol "Bayar Sekarang", sesi dipakai ulang selama
  belum kedaluwarsa) → webhook DOKU sukses **langsung aktifkan keanggotaan**
  (skip verifikasi admin, mirror §5 order — `activateFromPayment()`, BUKAN
  lewat aksi admin manual). Halaman Skin Club ikut memperbarui diri sendiri
  (polling ringan) begitu status berubah.
- **Alur transfer manual + bukti via WhatsApp TETAP ADA di kode** untuk
  pendaftaran yang sudah berjalan di alur itu sebelum fitur ini naik
  (`payment_gateway` kosong pada pendaftaran lama vs `doku` pada pendaftaran
  baru) — tidak lagi ditawarkan untuk pendaftaran baru. Rekening tujuan iuran
  (alur lama) tetap di Pengaturan (default BCA 8650850697, PT Prima Indah
  Esthera).
- Admin tetap bisa **aktifkan/tolak manual** (`Admin/MembershipController`)
  sebagai override — dipakai untuk alur lama, atau kasus khusus pendaftaran
  DOKU yang perlu campur tangan admin.
- Aktivasi (otomatis maupun manual) menerbitkan **nomor kartu** 12 digit +
  masa berlaku (`started_at` .. `expires_at`). Status: `pending → active →
  expired`, atau `pending → rejected` (dengan alasan). Tabel `memberships`
  (1 per akun), enum `MembershipStatus`.
- **Kartu keanggotaan digital** (nama, nomor, tipe VIP, status, expiration, QR)
  tampil di area Akun → Skin Club.
- Admin tidak dapat mendaftar Skin Club (middleware `customer`).
- **Diskon member tiap belanja** (klarifikasi klien 20/06/2026): member Skin Club
  aktif memasukkan **nomor member** saat checkout → diskon **10%** (besaran =
  `member_discount_percent`) atas subtotal, **tanpa ambang**. Nomor diverifikasi
  di server: harus **milik akun yang login** & keanggotaan aktif (auto-isi di
  field checkout). Aturan lama tetap berlaku berdampingan: non-member dapat 10%
  otomatis bila subtotal > ambang (`member_discount_threshold`, default 2 juta).
  Keduanya tidak menumpuk — diskon dihitung sekali. Free facewash & poin tidak
  berubah.

## 7. Pengiriman — Lion Parcel

- Origin: alamat gudang + kode pos dari Pengaturan. [DATA DARI KLIEN — belum ada]
- Ongkir: hitung berat total = Σ(weight_grams × qty), **pembulatan ke atas
  minimum 1 kg** dan kelipatan 1 kg (sesuaikan saat baca dokumen API resmi).
- Tampilkan pilihan layanan yang tersedia (mis. REGPACK dll) + estimasi + tarif.
- Pembuatan resi (airwaybill) dilakukan admin dari detail pesanan; nomor resi
  tampil ke pembeli + link/embed tracking.
- Tracking: tampilkan riwayat status dari API di halaman detail pesanan user.
- `LionParcelClient` WAJIB di belakang `ShippingProviderInterface`; semua call
  punya timeout + error handling ramah ("ongkir tidak tersedia, coba lagi").
- API key & base URL dari `.env` (`LIONPARCEL_API_KEY`). [DATA DARI KLIEN]

## 8. Gratis ongkir order pertama

- Banner site lama: "FREE SHIPPING ON FIRST ORDER" → diteruskan:
  pesanan pertama per akun (tidak termasuk pesanan dibatalkan) → ongkir Rp 0,
  tampil sebagai "Gratis Ongkir — Pesanan Pertama" di ringkasan.
- Toggle on/off + (opsional) batas maksimal subsidi ongkir di Pengaturan.
  [Konfirmasi: masih berlaku di web baru? batas nominal?]

## 9. Notifikasi email

- Trigger: (a) pesanan dibuat → instruksi bayar ke pembeli + notif ke admin,
  (b) bukti diterima admin/pembayaran terverifikasi → pembeli,
  (c) pesanan dikirim + nomor resi → pembeli, (d) bukti ditolak → pembeli.
- Pengirim via SMTP dari `.env`. [KREDENSIAL DARI KLIEN]
- Template email: sederhana, header navy, logo, ringkasan pesanan.

## 10. Laporan (dasar)

- Dashboard: pesanan baru hari ini, menunggu verifikasi, omzet bulan berjalan
  (pesanan `diproses`+), produk terlaris 30 hari.
- Halaman laporan: rentang tanggal → total pesanan, omzet, tabel produk
  terlaris; export CSV.

## 11. Lain-lain

- Tombol WhatsApp CS mengambang: `wa.me/6281190895700`. [Konfirmasi nomor]
- GA4 + Meta Pixel: render dari ID di Pengaturan/env; kosong = tidak render.
- Kontak footer: customercare@junso.id, IG/TikTok @junsoofficial,
  FB "Junso Official" (dari site lama — konfirmasi final).

## PERTANYAAN TERBUKA (tanya klien; default sudah aman dibangun)

| # | Hal | Default sementara |
|---|-----|-------------------|
| 1 | Earn rate poin | 1 poin / Rp 10.000, masuk saat selesai |
| 2 | Mekanisme redeem poin | Nonaktif (fase 2) |
| 3 | Besaran harga khusus >2jt | Diskon 10% subtotal |
| 4 | Ambang harga khusus per transaksi atau akumulasi? | Per transaksi |
| 5 | Gratis ongkir order pertama masih berlaku? Batas nominal? | Aktif, tanpa batas |
| 6 | Batas waktu bayar | 24 jam |
| 7 | Alamat gudang origin + kode pos | — (blocking Lion Parcel) |
| 8 | API key Lion Parcel + layanan yang dipakai | — (blocking) |
| 9 | Rekening transfer tujuan | — (blocking checkout demo) |
| 10 | Nomor WA CS final & email SMTP | Dari site lama |
| 11 | GA4 / Meta Pixel ID | Slot kosong |
