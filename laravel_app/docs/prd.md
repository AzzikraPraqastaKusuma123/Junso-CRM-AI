# PRD — Junso E-Commerce

Versi: 1.0 · Pemilik: Tabikpun.dev · Klien: PT Prima Indah Esthera (Junso)
Nilai proyek: Rp 3.000.000 · Timeline: 20 hari kerja · Stack: lihat CLAUDE.md

## 1. Ringkasan

Junso (skincare pria, junso.id) saat ini berjualan lewat Shopee; website lama
hanya katalog/brand. Proyek ini membangun **kanal jualan langsung pertama**
mereka: e-commerce dengan pembayaran transfer manual, pengiriman Lion Parcel,
dan program membership "Junso Club".

## 2. Tujuan

1. Pelanggan bisa belanja end-to-end: lihat produk → cart → checkout →
   bayar transfer → upload bukti → pesanan diverifikasi → dikirim dengan resi.
2. Admin mengelola toko mandiri: produk, pesanan, member, laporan dasar.
3. Member Junso Club mendapat poin dan harga khusus sesuai aturan.
4. Codebase menjadi base e-commerce reusable (lihat CLAUDE.md → Reusability).

## 3. Non-Goals (di luar scope — JANGAN dibangun)

- Payment gateway / pembayaran otomatis (tidak ada Midtrans/Xendit dkk).
- COD.
- Multi-vendor, multi-gudang, multi-bahasa, multi-currency.
- Aplikasi mobile.
- Migrasi data/pesanan dari Shopee.
- Sistem voucher/promo kompleks (satu-satunya promo: gratis ongkir order pertama).
- Review & rating produk (bisa jadi penawaran fase 2).

## 4. Pengguna

- **Guest** — lihat katalog & detail produk, isi cart (session).
- **Member** (akun terdaftar = anggota Junso Club) — checkout, riwayat pesanan,
  alamat, poin, harga khusus. **Checkout wajib login** (lihat business-rules).
- **Admin** — kelola produk/stok, verifikasi pembayaran, proses pesanan + resi,
  kelola member & poin, lihat laporan.

## 5. Halaman (sitemap)

### Publik (storefront — desain mengikuti junso.id, lihat design-system.md)
1. **Home** — hero, lineup produk, filosofi, "Three Steps", CTA Junso Club.
   Konten meneruskan gaya website lama.
2. **Shop / Katalog** — grid produk + harga, filter kategori sederhana.
3. **Detail Produk** — galeri, benefit, cara pemakaian, harga, qty, add to cart.
4. **Cart** — drawer + halaman; ubah qty, hapus item, subtotal.
5. **Checkout** — alamat, pilihan layanan + ongkir Lion Parcel otomatis,
   ringkasan (subtotal, diskon member bila ada, ongkir, total), buat pesanan.
6. **Instruksi Pembayaran & Upload Bukti** — rekening tujuan, countdown batas
   bayar, form upload bukti.
7. **Akun** — riwayat pesanan + status & tracking, detail pesanan, alamat
   tersimpan, saldo poin & riwayat poin.
8. **Junso Club** — penjelasan benefit, status keanggotaan, poin. Visual kartu
   navy (rujuk blok "JOIN THE CLUB" di footer site lama).
9. **Auth** — register, login, lupa password.
10. **Statis** — Tentang/Filosofi, Kontak, Kebijakan Privasi, Syarat & Ketentuan
    toko, Kebijakan Pengiriman & Pengembalian. (Konten dari klien; placeholder
    rapi bila belum tersedia.)

### Admin (`/admin` — fungsional, shadcn default + aksen navy)
1. **Dashboard** — ringkasan: pesanan baru, menunggu verifikasi, penjualan
   bulan ini, produk terlaris.
2. **Produk** — CRUD produk + varian + stok + foto.
3. **Pesanan** — daftar + filter status; detail: verifikasi bukti bayar
   (lihat gambar → terima/tolak), ubah status, buat resi Lion Parcel, tracking.
4. **Member** — daftar member, detail + riwayat pesanan & poin, penyesuaian
   poin manual (dengan catatan alasan).
5. **Laporan** — penjualan per periode, produk terlaris (tabel + export CSV).
6. **Pengaturan** — rekening pembayaran, alamat gudang asal, toggle gratis
   ongkir order pertama, earn-rate poin, ambang & besaran harga khusus.

## 6. Fitur inti (ringkas — detail aturan di business-rules.md)

- Katalog + varian + stok (Junso: 1 varian/produk, skema tetap support multi).
- Cart guest (session) & member (DB), merge saat login.
- Checkout + ongkir real-time Lion Parcel + gratis ongkir order pertama.
- Pembayaran transfer manual + upload bukti + verifikasi admin + auto-cancel
  bila lewat batas waktu.
- Junso Club: poin transaksi + harga khusus pembelian > Rp 2.000.000.
- Notifikasi email: pesanan dibuat, pembayaran terverifikasi, pesanan dikirim
  (berisi nomor resi).
- Tombol WhatsApp CS mengambang (wa.me/6281190895700 — konfirmasi nomor).
- SEO dasar: meta per halaman, slug bersih, sitemap.xml; GA4 + Meta Pixel
  (ID dari klien, slot disiapkan).
- Laporan penjualan dasar di dashboard admin.

## 7. Data produk awal

5 produk Junso sudah tersedia lengkap (nama, deskripsi, harga, SKU, barcode,
berat, dimensi) di `database/seeders/ProductSeeder.php` — berasal dari dokumen
brand resmi klien. Foto produk high-res menyusul dari klien.

## 8. Kriteria sukses (acceptance)

1. Satu alur pesanan utuh bisa didemokan: register → cart → checkout dengan
   ongkir Lion Parcel → upload bukti → admin verifikasi → admin buat resi →
   status & tracking tampil di akun pembeli → email terkirim di tiap titik.
2. Poin bertambah sesuai aturan saat pesanan selesai; harga khusus aktif
   otomatis di atas ambang.
3. Admin bisa CRUD produk dan stok berkurang benar saat pesanan dibuat/batal.
4. Tampilan storefront konsisten dengan design-system di desktop & mobile.
5. Semua deliverable pada proposal Section 8 terpenuhi.

## 9. Pemetaan timeline (dari proposal — 20 hari)

- Hari 1–2: desain & analisis (setup repo, skema DB, theming dasar).
- Hari 3–7: frontend storefront (home, katalog, detail, cart).
- Hari 8–13: backend + DB + dashboard admin (produk, order, verifikasi).
- Hari 14–17: membership + integrasi Lion Parcel + checkout end-to-end.
- Hari 18–19: testing & revisi minor.
- Hari 20: deploy & handover.

## 10. Pertanyaan terbuka

Daftar lengkap & status: lihat `docs/business-rules.md` bagian
"PERTANYAAN TERBUKA". Jangan finalisasi fitur terkait sebelum terjawab —
bangun dengan nilai default yang bisa diubah dari halaman Pengaturan admin.
