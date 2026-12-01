<?php

namespace Database\Seeders;

use App\Models\Testimonial;
use Illuminate\Database\Seeder;

/**
 * Testimoni awal (teks saja). Foto before/after diunggah admin belakangan
 * lewat panel — sengaja dikosongkan agar seeder tidak butuh aset gambar.
 */
class TestimonialSeeder extends Seeder
{
    public function run(): void
    {
        $testimonials = [
            [
                'author' => 'fahrisetiawan',
                'product_caption' => 'setelah rutin pakai Junso Acne Calming Toner Serum',
                'quote' => 'jujur ekspektasi gua biasa aja, tapi ternyata cocok di kulit gua. jerawat yang merah-merah mulai reda pelan-pelan dan bekasnya juga lebih samar. paling suka karena nggak bikin lengket sama sekali',
            ],
            [
                'author' => 'septiandavid',
                'product_caption' => 'setelah rutin pakai Junso Acne Spot Treatment',
                'quote' => 'gua pake pas ada jerawat gede yang merah dan sakit di pipi. malem dipake, besoknya lumayan lebih kempes dan nggak terlalu nyeri lagi. kecil tapi ternyata lumayan works',
            ],
            [
                'author' => 'fatihfahada',
                'product_caption' => 'setelah rutin pakai Junso Face Wash',
                'quote' => 'aku tipe yang muka gampang berminyak, dan face wash ini lumayan bantu ngontrol minyak di muka aku. yang paling penting nggak bikin kering walaupun dipake tiap hari',
            ],
            [
                'author' => 'rizkypratama',
                'product_caption' => 'setelah rutin pakai Junso Sunscreen',
                'quote' => 'biasanya males pakai sunscreen karena lengket dan bikin putih-putih. yang ini enteng, cepet nyerap, dan nggak ninggalin whitecast. sekarang jadi kepake tiap hari sebelum keluar',
            ],
            [
                'author' => 'bagas.adi',
                'product_caption' => 'setelah rutin pakai Junso Acne Calming Toner Serum',
                'quote' => 'kulit gua sensitif dan gampang kemerahan kalau salah produk. toner serum ini adem dipakenya, nggak perih, dan dalam dua mingguan tekstur kulit kerasa lebih kalem',
            ],
            [
                'author' => 'dimasaryo',
                'product_caption' => 'setelah rutin pakai paket Junso lengkap',
                'quote' => 'awalnya coba face wash dulu, cocok, akhirnya lanjut satu rangkaian. rutinitasnya simpel nggak ribet dan hasilnya keliatan dari muka yang lebih bersih dan nggak kusam',
            ],
        ];

        foreach ($testimonials as $index => $data) {
            Testimonial::query()->updateOrCreate(
                ['author' => $data['author']],
                [...$data, 'sort_order' => $index, 'is_active' => true],
            );
        }
    }
}
