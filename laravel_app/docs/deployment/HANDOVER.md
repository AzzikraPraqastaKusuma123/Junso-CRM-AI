# Panduan Pengelolaan Toko — Junso (untuk Tim Junso)

Dokumen ini menjelaskan cara mengelola toko online Junso dari **panel admin**,
dengan bahasa sederhana. Tidak perlu kemampuan teknis.

---

## 1. Masuk ke panel admin

1. Buka **https://junso.id/admin** (ganti dengan domain final).
2. Masuk memakai email & password admin yang diberikan vendor.
3. Bila pengunjung biasa membuka `/admin`, halaman ini tidak akan terlihat —
   hanya akun admin yang bisa masuk.

> **Penting:** segera ganti password admin setelah pertama kali masuk
> (menu Akun → Keamanan).

---

## 2. Dashboard

Halaman pertama menampilkan ringkasan harian:
- **Pesanan baru hari ini**
- **Menunggu verifikasi** (pelanggan sudah upload bukti, perlu dicek)
- **Omzet & jumlah pesanan bulan ini**
- **Produk terlaris** 30 hari terakhir

---

## 3. Mengelola Produk (menu **Produk**)

- **Tambah produk:** klik "+ Produk Baru". Isi nama, kategori, tagline,
  deskripsi, cara pakai. Lalu isi minimal satu **varian** (harga, SKU, berat,
  ukuran, stok). Centang "Produk aktif" agar tampil di toko.
- **Foto:** unggah satu atau beberapa foto di bagian Foto Produk. Bisa hapus
  foto lama dengan mengkliknya.
- **Stok:** ubah angka stok di varian — langsung memengaruhi ketersediaan di
  toko. Stok berkurang otomatis saat ada pesanan.
- **Sembunyikan produk:** hilangkan centang "Produk aktif" (produk hilang dari
  toko tapi tetap muncul di riwayat pesanan lama).
- **Hapus produk:** tombol Hapus (konfirmasi dulu).

> Satu produk boleh punya beberapa varian (mis. ukuran berbeda). Beri **Nama
> Varian** yang jelas, mis. "100 ml". Pilih salah satu sebagai "varian utama".

---

## 4. Memproses Pesanan (menu **Pesanan**)

Alur sebuah pesanan: **Menunggu Pembayaran → Menunggu Verifikasi → Diproses →
Dikirim → Selesai**.

1. **Verifikasi pembayaran:** buka pesanan berstatus "Menunggu Verifikasi".
   Lihat **bukti pembayaran** yang diunggah pelanggan.
   - **Terima** → pesanan jadi "Diproses". Pelanggan otomatis dapat email.
   - **Tolak** → isi alasannya. Pelanggan diberi tahu dan bisa unggah ulang.
2. **Buat resi:** pada pesanan "Diproses", klik "Buat Resi Lion Parcel".
   Pesanan jadi "Dikirim" dan pelanggan menerima email berisi nomor resi.
3. **Selesai:** klik "Tandai Selesai" setelah barang diterima — pelanggan
   otomatis mendapat **poin Junso Club**. (Sistem juga menyelesaikan otomatis
   beberapa hari setelah dikirim.)

Pesanan yang tidak dibayar hingga batas waktu akan **otomatis dibatalkan** dan
stoknya dikembalikan.

---

## 5. Member Junso Club (menu **Member**)

- Lihat daftar pelanggan beserta jumlah pesanan & saldo poin.
- Buka detail member untuk melihat riwayat pesanan & poin.
- **Sesuaikan poin manual** (mis. bonus atau koreksi) — wajib isi alasan,
  tercatat di riwayat. Gunakan angka negatif untuk mengurangi.

---

## 6. Laporan (menu **Laporan**)

- Pilih rentang tanggal → lihat total pesanan (yang sudah dibayar), omzet, dan
  produk terlaris.
- Klik **Export CSV** untuk mengunduh data (bisa dibuka di Excel) untuk
  pembukuan.

---

## 7. Pengaturan (menu **Pengaturan**)

Di sini Anda bisa mengubah sendiri tanpa bantuan programmer:
- **Rekening pembayaran** (nama bank, nomor, atas nama) — langsung tampil di
  halaman pembayaran pelanggan.
- **Alamat & kode pos gudang** — dipakai menghitung ongkir.
- **Batas waktu pembayaran** & **berapa hari** pesanan otomatis dianggap selesai.
- **Tombol gratis ongkir** pesanan pertama (nyala/mati).
- **Aturan poin** (berapa rupiah untuk 1 poin) serta **ambang & besaran diskon
  member**.
- **Nomor WhatsApp** Customer Care.

Setiap perubahan langsung berlaku di toko.

---

## 8. Tips & catatan

- **Email** pesanan terkirim otomatis (instruksi bayar, verifikasi, resi).
  Pastikan vendor sudah memasang pengaturan email server.
- **Foto produk** sebaiknya rasio konsisten (potret) agar rapi di katalog.
- Bila ada kendala teknis, hubungi vendor (Tabikpun.dev / Dwi Aji Cahyono).

Selamat berjualan! 🚀
