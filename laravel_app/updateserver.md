# Update Server — Junso (cara cepat)

Runbook update: **deploy ke server (junso.id) + push ke GitHub** sekaligus.

> Cukup bilang ke Claude: **"jalankan updateserver.md"** — nanti dijalankan
> sesuai langkah di bawah. Atau jalankan sendiri di terminal dari folder
> `junso-ecommerce/`.

---

## Cara tercepat (1 perintah)

```bash
./update.sh "pesan singkat perubahan"
```

Ini otomatis: build frontend → upload file yang berubah ke server → `git commit`
→ `git push` ke `origin/main`.

### Bila ada hal khusus, tambahkan flag:

| Situasi | Perintah |
|---|---|
| Ubah kode / tampilan / teks (paling sering) | `./update.sh "pesan"` |
| **+ ada migration baru** (tabel/kolom DB) | `./update.sh "pesan" --migrate` |
| **+ tambah/update package composer** | `./update.sh "pesan" --vendor` |
| Gabungan | `./update.sh "pesan" --vendor --migrate` |

Contoh:
```bash
./update.sh "perbaiki tampilan ongkir di checkout"
./update.sh "tambah halaman statis FAQ" --migrate
```

---

## Apa yang terjadi (urutan & pengaman)

1. **Deploy server** (`./deploy.sh`): `npm run build` di laptop → upload
   `public/build` ke `shop/build` + kode ke `laravel_app/` (hanya file berubah).
   - **Tidak pernah** menimpa di server: `.env`, `storage/` (gambar upload &
     log), `vendor/` (kecuali `--vendor`).
2. **Update GitHub**: `git add -A` → `git commit` → `git push origin main`.
   - Kalau deploy gagal, **GitHub tidak diupdate** (biar tidak nyimpan kode rusak).
   - Berkas rahasia (`.env`, `.deploy.env`, `deploycred`) otomatis ditolak ikut commit.
   - Kalau tidak ada perubahan, langkah commit dilewati.

> Catatan: tahap `--migrate` kadang menampilkan exit 141 (SIGPIPE) walau migrasi
> **sukses** — `update.sh` sudah menanganinya, jadi proses tetap lanjut.

---

## Kalau mau manual (tanpa `update.sh`)

```bash
# 1) Deploy ke server
./deploy.sh            # atau: ./deploy.sh --migrate / --vendor

# 2) Update GitHub
git add -A
git commit -m "pesan singkat perubahan"
git push origin main
```

---

## Prasyarat (sekali setup, sudah terpenuhi)

- `lftp` terpasang (`brew install lftp`) — untuk upload FTP.
- `.deploy.env` berisi kredensial FTP (gitignored, **jangan** dibagikan).
- Login GitHub aktif (sudah bisa `git push`).

Detail teknis server ada di **`DEPLOY.md`**.
