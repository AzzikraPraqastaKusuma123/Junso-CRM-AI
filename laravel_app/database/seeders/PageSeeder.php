<?php

namespace Database\Seeders;

use App\Models\Page;
use Illuminate\Database\Seeder;

/**
 * Contoh halaman statis kustom (CMS). Idempotent — aman dijalankan ulang.
 * Konten placeholder yang sudah rapi; admin bisa mengubah/menghapus dari panel
 * "Halaman". URL publik di root, mis. /faq, /cara-pemesanan.
 */
class PageSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->pages() as $page) {
            Page::query()->updateOrCreate(['slug' => $page['slug']], $page);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function pages(): array
    {
        return [
            [
                'slug' => 'kebijakan-kami',
                'title' => 'Kebijakan Kami',
                'banner_path' => null,
                'meta_title' => 'Kebijakan Kami — Junso',
                'meta_description' => 'Prinsip dan komitmen Junso: kualitas, transparansi, dan privasi pelanggan.',
                'is_active' => true,
                'blocks' => [
                    ['type' => 'heading', 'level' => 2, 'text' => 'Komitmen Kami'],
                    ['type' => 'paragraph', 'text' => 'Junso berkomitmen menghadirkan produk perawatan kulit pria yang aman, efektif, dan transparan. Setiap kebijakan di halaman ini dibuat untuk melindungi kenyamanan dan kepercayaan Anda sebagai pelanggan.'],
                    ['type' => 'heading', 'level' => 3, 'text' => 'Kualitas Produk'],
                    ['type' => 'paragraph', 'text' => 'Seluruh produk melalui kontrol kualitas dan mencantumkan bahan aktif secara jujur. Bila Anda menerima produk yang tidak sesuai, hubungi Customer Care kami.'],
                    ['type' => 'heading', 'level' => 3, 'text' => 'Privasi Data'],
                    ['type' => 'paragraph', 'text' => 'Data yang Anda berikan saat mendaftar dan memesan hanya digunakan untuk memproses pesanan dan tidak dibagikan ke pihak ketiga selain untuk keperluan pengiriman.'],
                    ['type' => 'button', 'label' => 'Hubungi Kami', 'url' => '/kontak'],
                ],
            ],
            [
                'slug' => 'faq',
                'title' => 'Pertanyaan Umum (FAQ)',
                'banner_path' => null,
                'meta_title' => 'FAQ — Pertanyaan Umum Seputar Junso',
                'meta_description' => 'Jawaban atas pertanyaan yang sering diajukan seputar produk, pemesanan, dan pengiriman Junso.',
                'is_active' => true,
                'blocks' => [
                    ['type' => 'heading', 'level' => 2, 'text' => 'Seputar Produk'],
                    ['type' => 'heading', 'level' => 3, 'text' => 'Apakah produk Junso cocok untuk semua jenis kulit?'],
                    ['type' => 'paragraph', 'text' => 'Formula Junso dirancang untuk kulit pria dan umumnya aman untuk semua jenis kulit. Untuk kulit sangat sensitif, lakukan uji pakai (patch test) terlebih dahulu.'],
                    ['type' => 'heading', 'level' => 3, 'text' => 'Bagaimana cara penggunaan yang benar?'],
                    ['type' => 'paragraph', 'text' => 'Setiap produk mencantumkan cara pakai pada halaman detailnya. Ikuti urutan rutinitas yang dianjurkan untuk hasil terbaik.'],
                    ['type' => 'heading', 'level' => 2, 'text' => 'Seputar Pesanan'],
                    ['type' => 'heading', 'level' => 3, 'text' => 'Bagaimana cara memesan?'],
                    ['type' => 'paragraph', 'text' => 'Pilih produk, masukkan ke keranjang, lalu lanjut ke checkout. Lihat panduan lengkap di halaman Cara Pemesanan.'],
                    ['type' => 'heading', 'level' => 3, 'text' => 'Metode pembayaran apa yang tersedia?'],
                    ['type' => 'paragraph', 'text' => 'Saat ini pembayaran dilakukan via transfer bank manual sesuai instruksi pada halaman pesanan. Pesanan diproses setelah pembayaran terverifikasi.'],
                    ['type' => 'button', 'label' => 'Lihat Cara Pemesanan', 'url' => '/cara-pemesanan'],
                ],
            ],
            [
                'slug' => 'cara-pemesanan',
                'title' => 'Cara Pemesanan',
                'banner_path' => null,
                'meta_title' => 'Cara Pemesanan di Junso',
                'meta_description' => 'Panduan langkah demi langkah memesan produk Junso, dari pilih produk hingga pembayaran.',
                'is_active' => true,
                'blocks' => [
                    ['type' => 'paragraph', 'text' => 'Memesan di Junso mudah. Ikuti langkah berikut.'],
                    ['type' => 'heading', 'level' => 3, 'text' => '1. Pilih Produk'],
                    ['type' => 'paragraph', 'text' => 'Telusuri katalog dan buka detail produk untuk membaca manfaat serta cara pakai, lalu tambahkan ke keranjang.'],
                    ['type' => 'heading', 'level' => 3, 'text' => '2. Periksa Keranjang'],
                    ['type' => 'paragraph', 'text' => 'Buka keranjang untuk meninjau jumlah dan item. Anda bisa mengubah kuantitas atau menghapus item sebelum melanjutkan.'],
                    ['type' => 'heading', 'level' => 3, 'text' => '3. Checkout & Alamat'],
                    ['type' => 'paragraph', 'text' => 'Masuk ke akun, isi alamat pengiriman, dan pilih layanan pengiriman. Ongkos kirim dihitung otomatis sesuai tujuan.'],
                    ['type' => 'heading', 'level' => 3, 'text' => '4. Pembayaran'],
                    ['type' => 'paragraph', 'text' => 'Lakukan pembayaran sesuai instruksi, lalu unggah bukti transfer. Setelah terverifikasi, pesanan Anda diproses dan dikirim.'],
                    ['type' => 'button', 'label' => 'Mulai Belanja', 'url' => '/shop'],
                ],
            ],
            [
                'slug' => 'garansi-pengembalian',
                'title' => 'Garansi & Pengembalian',
                'banner_path' => null,
                'meta_title' => 'Garansi & Pengembalian — Junso',
                'meta_description' => 'Ketentuan garansi dan prosedur pengembalian produk Junso bila terjadi kendala.',
                'is_active' => true,
                'blocks' => [
                    ['type' => 'heading', 'level' => 2, 'text' => 'Jaminan Kami'],
                    ['type' => 'paragraph', 'text' => 'Kami ingin Anda puas dengan setiap pembelian. Bila produk diterima dalam kondisi rusak atau salah kirim, kami siap membantu menyelesaikannya.'],
                    ['type' => 'heading', 'level' => 3, 'text' => 'Syarat Pengembalian'],
                    ['type' => 'paragraph', 'text' => 'Laporkan dalam 2x24 jam sejak produk diterima, sertakan foto produk dan kemasan. Produk yang dapat dikembalikan adalah yang rusak saat diterima atau tidak sesuai pesanan.'],
                    ['type' => 'heading', 'level' => 3, 'text' => 'Cara Mengajukan'],
                    ['type' => 'paragraph', 'text' => 'Hubungi Customer Care kami melalui WhatsApp atau email dengan menyertakan nomor pesanan. Tim kami akan memandu proses selanjutnya.'],
                    ['type' => 'button', 'label' => 'Hubungi Customer Care', 'url' => '/kontak'],
                ],
            ],
        ];
    }
}
