# Dokumentasi Deploy & Handover — Junso E-Commerce

Folder ini berisi panduan untuk **merilis** website ke server produksi dan
**menyerahkannya** ke klien (PT Prima Indah Esthera / Junso).

## Isi folder

| Berkas | Untuk siapa | Isi |
|---|---|---|
| [`DEPLOY.md`](DEPLOY.md) | Teknis / DevOps | Langkah deploy ke server, web server, queue worker, scheduler/cron, optimasi |
| [`.env.production.example`](.env.production.example) | Teknis | Template konfigurasi produksi (salin jadi `.env`, isi sesuai server) |
| [`GO-LIVE-CHECKLIST.md`](GO-LIVE-CHECKLIST.md) | Teknis | Daftar centang sebelum & sesudah situs online |
| [`HANDOVER.md`](HANDOVER.md) | Klien (non-teknis) | Cara mengelola toko dari panel admin (produk, pesanan, pengaturan) |

## Ringkasan stack (untuk admin server)

- **PHP 8.3+** dengan ekstensi standar Laravel (lihat DEPLOY.md)
- **MySQL 8** (produksi)
- **Node.js 20+** (hanya untuk build aset; tidak perlu berjalan terus)
- **Web server**: Nginx/Apache dengan document root `public/`
- **Wajib berjalan terus**: 1 **queue worker** (kirim email) + **cron scheduler**
  (auto-batal pesanan kedaluwarsa & auto-selesai pesanan terkirim)

## Urutan baca

1. Teknis: `DEPLOY.md` → `.env.production.example` → `GO-LIVE-CHECKLIST.md`
2. Setelah online, serahkan `HANDOVER.md` ke tim Junso.
