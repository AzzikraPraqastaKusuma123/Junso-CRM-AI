<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Services\SettingsService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman statis (Tentang, Kontak, Privasi, S&K, Pengiriman). Konten final
 * menyusul dari klien — sementara placeholder rapi (docs/prd.md §5.10).
 */
class PageController extends Controller
{
    /**
     * @return array<string, array{title: string, intro: string, sections: array<int, array{heading: string, body: string}>}>
     */
    private function pages(SettingsService $settings): array
    {
        $wa = $settings->get('whatsapp_number');

        return [
            'tentang' => [
                'title' => 'Tentang Junso',
                'intro' => 'Junso adalah lini perawatan kulit presisi untuk pria — formula klinis, rutinitas sederhana, hasil yang terukur.',
                'sections' => [
                    ['heading' => 'Filosofi Kami', 'body' => 'Junso lahir dari keyakinan bahwa perawatan kulit pria tidak harus rumit. Setiap produk dirancang untuk satu tujuan yang jelas, dengan bahan aktif yang teruji dan tekstur yang nyaman dipakai sehari-hari.'],
                    ['heading' => 'Komitmen', 'body' => 'Kami berkomitmen menghadirkan produk berkualitas dengan transparansi bahan dan manfaat. (Konten lengkap akan diperbarui oleh tim Junso.)'],
                ],
            ],
            'kontak' => [
                'title' => 'Kontak',
                'intro' => 'Ada pertanyaan? Tim Customer Care kami siap membantu.',
                'sections' => [
                    ['heading' => 'Email', 'body' => (string) config('store.contact_email')],
                    ['heading' => 'WhatsApp', 'body' => $wa ? "Chat kami di wa.me/{$wa}" : 'Segera tersedia.'],
                    ['heading' => 'Media Sosial', 'body' => 'Instagram & TikTok @'.config('store.social.instagram')],
                ],
            ],
            'kebijakan-privasi' => [
                'title' => 'Kebijakan Privasi',
                'intro' => 'Privasi Anda penting bagi kami.',
                'sections' => [
                    ['heading' => 'Data yang Kami Kumpulkan', 'body' => 'Kami mengumpulkan data yang Anda berikan saat mendaftar dan memesan (nama, email, alamat pengiriman) semata untuk memproses pesanan. (Teks final dari klien.)'],
                    ['heading' => 'Penggunaan Data', 'body' => 'Data Anda tidak dibagikan ke pihak ketiga selain untuk keperluan pengiriman pesanan.'],
                ],
            ],
            'syarat-ketentuan' => [
                'title' => 'Syarat & Ketentuan',
                'intro' => 'Dengan berbelanja di Junso, Anda menyetujui ketentuan berikut.',
                'sections' => [
                    ['heading' => 'Pemesanan', 'body' => 'Pesanan diproses setelah pembayaran terverifikasi. Harga dan ketersediaan dapat berubah sewaktu-waktu. (Teks final dari klien.)'],
                    ['heading' => 'Pembayaran', 'body' => 'Pembayaran dilakukan via transfer bank manual sesuai instruksi pada halaman pesanan.'],
                ],
            ],
            'pengiriman-pengembalian' => [
                'title' => 'Pengiriman & Pengembalian',
                'intro' => 'Informasi seputar pengiriman dan pengembalian produk.',
                'sections' => [
                    ['heading' => 'Pengiriman', 'body' => 'Pesanan dikirim melalui Lion Parcel ke seluruh Indonesia. Nomor resi diberikan setelah pesanan dikirim. Pesanan pertama gratis ongkir.'],
                    ['heading' => 'Pengembalian', 'body' => 'Hubungi Customer Care dalam 2x24 jam bila produk diterima dalam kondisi rusak. (Kebijakan final dari klien.)'],
                ],
            ],
        ];
    }

    public function __invoke(string $slug, SettingsService $settings): Response
    {
        $pages = $this->pages($settings);

        abort_unless(isset($pages[$slug]), 404);

        return Inertia::render('static/page', $pages[$slug]);
    }
}
