<?php

/*
|--------------------------------------------------------------------------
| Pengaturan toko — default awal
|--------------------------------------------------------------------------
| Semua hal spesifik brand/toko hidup di file ini (CLAUDE.md "Reusability").
| Nilai bertanda [Pengaturan] adalah DEFAULT yang nantinya bisa diubah admin
| dari halaman Pengaturan (tabel settings) — baca via Setting::get() dengan
| fallback ke config ini. Status pertanyaan terbuka: docs/business-rules.md.
*/

return [

    'name' => 'Junso',

    // Zona waktu operasional toko (app.timezone tetap UTC). Dipakai untuk
    // aturan berbasis tanggal kalender, mis. masa berlaku voucher.
    'timezone' => 'Asia/Jakarta',

    // Branding yang bisa diganti admin (nama brand di atas, logo & favicon di
    // bawah). null = pakai bawaan (tulisan brand untuk logo, file statis untuk
    // favicon di public/). Path relatif terhadap disk "public". [Pengaturan]
    'branding' => [
        'logo' => null,
        'favicon' => null,
    ],

    // SEO & pratinjau saat link dibagikan (Open Graph / WhatsApp / sosial media).
    // Semua bisa diganti admin (Pengaturan → Branding). title null = pakai nama
    // brand; share_image = path relatif disk "public". [Pengaturan]
    'seo' => [
        'title' => null,
        'description' => 'Junso — perawatan kulit pria yang simpel dan efektif. Belanja skincare resmi Junso langsung dari toko online kami.',
        'share_image' => null,
    ],

    // Batas bayar transfer manual, jam. [Pengaturan]
    'payment_deadline_hours' => 24,

    // Pesanan "dikirim" otomatis jadi "selesai" setelah N hari. [Pengaturan]
    'auto_complete_days' => 7,

    // Poin Junso Club: 1 poin per N rupiah subtotal produk (bukan ongkir),
    // dibulatkan ke bawah, masuk saat pesanan selesai. [Pengaturan]
    'points' => [
        'rupiah_per_point' => 10_000,
    ],

    // Harga khusus member: diskon atas subtotal bila subtotal produk
    // satu transaksi melebihi ambang. [Pengaturan]
    'member_discount' => [
        'threshold' => 2_000_000,
        'percent' => 10,
    ],

    // Gratis ongkir pesanan pertama per akun ("FREE SHIPPING ON FIRST ORDER").
    // max_subsidy null = tanpa batas. [Pengaturan]
    'free_shipping_first_order' => [
        'enabled' => true,
        'max_subsidy' => null,
    ],

    // Banner pengumuman di atas header storefront. enabled = false → tidak
    // dirender. Teks bisa diganti admin dari halaman Pengaturan. [Pengaturan]
    'announcement' => [
        'enabled' => true,
        'text' => 'Free Shipping on First Order',
    ],

    // Daftar rekening tujuan transfer manual — boleh lebih dari satu, pelanggan
    // pilih salah satu. Default dari .env (satu rekening) bila diisi.
    // [Pengaturan — DATA DARI KLIEN, belum ada]
    'bank_accounts' => array_filter([
        [
            'bank' => env('STORE_BANK_NAME'),
            'account_number' => env('STORE_BANK_ACCOUNT_NUMBER'),
            'account_holder' => env('STORE_BANK_ACCOUNT_HOLDER'),
        ],
    ], fn (array $acc): bool => ! empty($acc['account_number'])),

    // Alamat gudang asal pengiriman. [Pengaturan — DATA DARI KLIEN, belum ada]
    // Kode pos default placeholder (Jakarta Timur) agar perhitungan ongkir bisa
    // didemokan dengan provider tiruan sebelum data gudang asli tersedia —
    // timpa via Pengaturan admin atau STORE_ORIGIN_POSTAL_CODE.
    'origin' => [
        'address' => env('STORE_ORIGIN_ADDRESS'),
        'postal_code' => env('STORE_ORIGIN_POSTAL_CODE', '13740'),
    ],

    // Junso Skin Club — keanggotaan berbayar OPSIONAL (tier VIP) di atas akun
    // biasa. Iuran transfer manual; bukti dikirim via WhatsApp; admin aktifkan
    // manual (berlaku N bulan). Semua nilai bisa diubah admin. [Pengaturan]
    'membership' => [
        'fee' => 150_000,
        'duration_months' => 12,
        'benefit_text' => 'Gratis facewash senilai Rp279.000',
        'bank' => env('STORE_MEMBERSHIP_BANK', 'BCA'),
        'account_number' => env('STORE_MEMBERSHIP_ACCOUNT_NUMBER', '8650850697'),
        'account_holder' => env('STORE_MEMBERSHIP_ACCOUNT_HOLDER', 'PT Prima Indah Esthera'),
        // Promo facewash gratis — sementara, dimatikan admin kalau promo selesai.
        // Saat aktif, member isi alamat terstruktur & ongkir dihitung asli (Biteship).
        // Default: ongkir ditambahkan ke total bayar member. Kalau
        // facewash_free_shipping_enabled dinyalakan, ongkir ditanggung Junso
        // (tidak dibebankan ke member) — kurir tetap dihitung untuk cetak resi.
        'facewash_promo_enabled' => true,
        'facewash_free_shipping_enabled' => false,
        'facewash_weight_grams' => 200,
    ],

    // Tombol WhatsApp CS mengambang. [Konfirmasi nomor — dari site lama]
    'whatsapp' => env('STORE_WHATSAPP_NUMBER', '6281190895700'),

    'contact_email' => 'customercare@junso.id',

    'social' => [
        'instagram' => 'junsoofficial',
        'tiktok' => 'junsoofficial',
        'facebook' => 'Junso Official',
        // URL halaman Facebook resmi — kosong sampai dikonfirmasi klien
        // (business-rules §11). Footer menampilkan tautan hanya bila terisi.
        'facebook_url' => env('STORE_FACEBOOK_URL'),
    ],

    // Banner hero default — kosong sampai admin mengunggah lewat Pengaturan.
    'hero_banners' => [],

    // Kosong = script tidak dirender. [ID DARI KLIEN]
    'analytics' => [
        'ga4_id' => env('GA4_MEASUREMENT_ID'),
        'meta_pixel_id' => env('META_PIXEL_ID'),
    ],

    // Password akun admin yang dibuat seeder — ganti saat handover.
    // `?:` agar nilai kosong di .env tetap jatuh ke default (bukan string kosong).
    'seed_admin_password' => env('SEED_ADMIN_PASSWORD') ?: 'password',

];
