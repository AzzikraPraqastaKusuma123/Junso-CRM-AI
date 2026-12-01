# Design System — Junso

Sumber: website junso.id (screenshot referensi) + dokumen brand resmi klien.
Karakter: premium editorial, maskulin, klinis-presisi. Dua warna, banyak ruang
kosong, serif untuk display. JANGAN menambah warna atau efek di luar dokumen ini.

## 1. Warna

| Token            | Nilai     | Pakai untuk |
|------------------|-----------|-------------|
| `navy`           | `#09103A` | Warna utama: tombol, heading, link aktif, footer/kartu Club, announcement bar |
| `navy-hover`     | `#111A4F` | Hover tombol/link navy |
| `surface`        | `#FFFFFF` | Latar halaman |
| `surface-muted`  | `#F4F4F5` | Latar foto produk, section selang-seling |
| `border-subtle`  | `#E4E4E7` | Divider & border tipis |
| `text-primary`   | `#18181B` | Body text |
| `text-muted`     | `#71717A` | Caption, label sekunder, harga coret |
| `success`        | `#15803D` | Status positif (verifikasi, selesai) — admin & status saja |
| `danger`         | `#B91C1C` | Error/validasi — form & admin saja |

Aturan: storefront publik hanya navy + abu + putih. Hijau/merah TIDAK boleh
muncul sebagai elemen dekoratif storefront — hanya status & validasi.

## 2. Tipografi

- **Display (serif): Cormorant Garamond** — weight 500/600.
  Pakai untuk: logo text, heading section, judul produk besar, angka harga
  besar di detail produk, heading kartu Club.
- **Body (sans): Inter** — weight 400/500/600.
  Pakai untuk: paragraf, form, tabel, tombol kecil, admin keseluruhan.
- **Label/eyebrow**: Inter 500, uppercase, `tracking-[0.18em]`, ukuran 11–12px,
  warna `text-muted` (contoh: "THE LINEUP", "JUNSO CLUB").
- Muat via Bunny Fonts (GDPR-friendly, drop-in Google Fonts):
  `https://fonts.bunny.net/css?family=cormorant-garamond:500,600|inter:400,500,600`

## 3. Tailwind v4 — `resources/css/app.css`

```css
@import "tailwindcss";

@theme {
  --color-navy: #09103A;
  --color-navy-hover: #111A4F;
  --color-surface: #FFFFFF;
  --color-surface-muted: #F4F4F5;
  --color-border-subtle: #E4E4E7;
  --color-text-primary: #18181B;
  --color-text-muted: #71717A;

  --font-display: "Cormorant Garamond", Georgia, serif;
  --font-sans: "Inter", ui-sans-serif, system-ui, sans-serif;

  --radius-none: 0px;
}
```

Catatan Tailwind 4: tidak ada `tailwind.config.js`; semua token di `@theme`.
Class jadi tersedia otomatis: `bg-navy`, `text-text-muted`, `font-display`, dst.

## 4. shadcn/ui — WAJIB override sebelum dipakai

Default shadcn = rounded + abu netral → TIDAK sesuai Junso. Setelah init:

1. Set di CSS variables shadcn (`:root` di app.css):
   - `--radius: 0rem;`  ← semua komponen jadi kotak tajam
   - `--primary: #09103A;` `--primary-foreground: #FFFFFF;`
   - `--ring: #09103A;`
2. Font: pastikan komponen mewarisi `--font-sans` (Inter).
3. Komponen yang dipakai (install seperlunya, jangan borong):
   `button`, `input`, `label`, `select`, `textarea`, `dialog`, `sheet` (cart
   drawer), `table`, `badge`, `tabs`, `sonner` (toast), `dropdown-menu`,
   `card` (admin saja), `separator`, `skeleton`.
4. Storefront publik: minimalisir "rasa shadcn" — tombol & heading pakai gaya
   custom di bawah; shadcn lebih banyak untuk form, drawer, dialog, dan admin.

## 5. Pola komponen storefront

- **Tombol primer**: persegi tajam, `bg-navy text-white`, padding `px-8 py-3`,
  teks Inter 500 uppercase `tracking-[0.12em]` ukuran 12–13px,
  hover `bg-navy-hover`. Varian outline: `border border-navy text-navy`.
- **Section header**: eyebrow uppercase kecil di atas + judul `font-display`
  besar (36–52px) warna navy. Contoh: "THE LINEUP" / "JUNSO Precision System".
- **Product card**: foto rasio 4:5 di latar `surface-muted`, tanpa border;
  di bawahnya ukuran kecil `text-muted` (mis. "100ml / 3.4 fl oz"), nama produk
  `font-display` uppercase 15–16px navy, lalu harga Inter 600.
  Tombol "Tambah ke Keranjang" muncul jelas (mobile selalu tampak; desktop
  boleh on-hover overlay bawah foto).
- **Harga**: format `Rp 279.000`. Saat harga khusus member aktif: harga normal
  dicoret `text-muted`, harga member navy + badge kecil "MEMBER".
- **Announcement bar**: `bg-navy` teks putih uppercase kecil (meneruskan
  "FREE SHIPPING ON FIRST ORDER").
- **Order status stepper**: horizontal, titik + garis tipis; step aktif navy,
  selesai navy terisi, depan abu `border-subtle`. Label Inter 11px uppercase.
- **Kartu Junso Club**: `bg-navy` teks putih, heading `font-display` putih,
  tombol putih teks navy (rujuk blok "JOIN THE CLUB" footer site lama).
- **Foto langkah pemakaian**: rounded besar (`rounded-3xl`) — SATU-SATUNYA
  elemen rounded di storefront, meneruskan gaya site lama.

## 6. Layout & spacing

- Container maks `1280px`, padding samping 16/24/48px (mobile/tablet/desktop).
- Section padding vertikal besar: 64–96px. Junso = banyak napas.
- Divider antar blok: garis 1px `border-subtle`, bukan shadow.
- Hindari shadow di storefront (kesan flat-premium); shadow ringan boleh di
  admin dan elemen melayang (drawer, dialog, dropdown).

## 7. Admin

Fungsional > estetik: shadcn default + `--radius: 0` + aksen navy sudah cukup.
Sidebar navy gelap, konten putih, tabel padat, badge status berwarna
(menunggu=abu, verifikasi=kuning `#A16207`, diproses=navy, dikirim=biru
`#1D4ED8`, selesai=hijau, batal=merah). Badge admin boleh berwarna — ini
pengecualian sadar dari aturan dua-warna storefront.

## 8. Aset

- Logo: minta PNG transparan + SVG (terang & gelap) dari klien — gambar di PDF
  brand TIDAK layak produksi. Sementara: wordmark "Junso" `font-display` 600.
- Foto produk: latar abu netral seperti site lama; jangan beri border.
- Favicon: huruf "J" `font-display` putih di kotak navy (sementara, sampai
  klien kirim resmi).
