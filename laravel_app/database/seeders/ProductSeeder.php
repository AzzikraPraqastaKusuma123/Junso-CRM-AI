<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Data resmi dari dokumen brand Junso (PT Prima Indah Esthera).
 * Harga = integer rupiah. Berat = gram. Dimensi = cm (P × L × T).
 *
 * Catatan: sesuaikan nama kolom dengan migration final bila berbeda.
 * Setiap produk dibuat dengan SATU varian default (skema tetap multi-variant).
 */
class ProductSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            'face-cleanser' => 'Face Cleanser',
            'sunscreen' => 'Sunscreen',
            'acne-spot' => 'Acne Spot',
            'toner-serum' => 'Toner Serum',
            'hair-cream' => 'Hair Cream',
        ];

        $categoryIds = [];
        foreach ($categories as $slug => $name) {
            $categoryIds[$slug] = Category::updateOrCreate(
                ['slug' => $slug],
                ['name' => $name]
            )->id;
        }

        $products = [
            [
                'category' => 'face-cleanser',
                'name' => 'Junso Daily Face Cleanser',
                'tagline' => 'Deep Clean • Oil Balanced • Non-Stripping',
                'size_label' => '100 ml / 3.4 fl oz',
                'short_description' => 'Pembersih wajah presisi dengan Niacinamide dan Barrier Care Complex — membersihkan minyak berlebih dan residu polusi tanpa membuat kulit ketarik.',
                'description' => "Dirancang untuk pria yang menginginkan perawatan kulit yang lebih presisi, bukan sekadar skincare biasa.\n\nJunso Daily Face Cleanser membersihkan minyak berlebih, kotoran, dan residu polusi secara menyeluruh tanpa mengganggu keseimbangan alami kulit. Diperkaya Niacinamide dan Barrier Care Complex untuk membantu mengontrol produksi minyak sekaligus mendukung kekuatan skin barrier.\n\nTekstur gel ringan memberikan pembersihan efektif namun tetap lembut — tidak membuat kulit terasa ketarik.",
                'sku' => 'JUNSOFW',
                'barcode' => '8994578010016',
                'price' => 279000,
                'weight_grams' => 100,
                'length_cm' => 4.5,
                'width_cm' => 4.5,
                'height_cm' => 14.4,
            ],
            [
                'category' => 'sunscreen',
                'name' => 'Junso Sun Shield Spray',
                'tagline' => 'SPF 50 • Hybrid UV Filters • Tone Balanced • Barrier Support',
                'size_label' => '50 ml / 1.69 fl oz',
                'short_description' => 'Sunscreen spray ultra ringan SPF 50 dengan Niacinamide & Ceramide — perlindungan UVA/UVB harian tanpa rasa lengket.',
                'description' => "Perlindungan kulit modern yang dikembangkan untuk ritme aktivitas pria sehari-hari.\n\nJunso Sun Shield Spray menggabungkan Hybrid UV Filters dengan teknologi perawatan kulit untuk melindungi dari paparan sinar matahari sekaligus menjaga kekuatan skin barrier. Diperkaya Niacinamide dan Ceramide untuk menjaga keseimbangan kulit dari stres lingkungan.\n\nTekstur spray ultra ringan menyerap cepat tanpa lengket — praktis dipakai ulang kapan saja.",
                'sku' => 'JUNSOSS',
                'barcode' => '8994578020015',
                'price' => 389000,
                'weight_grams' => 50,
                'length_cm' => 3.4,
                'width_cm' => 3.5,
                'height_cm' => 15.5,
            ],
            [
                'category' => 'toner-serum',
                'name' => 'Junso Acne Calming Toner Serum',
                'tagline' => 'Oil Regulated • Breakout Reduced • Barrier Maintained',
                'size_label' => '30 ml / 1 fl oz',
                'short_description' => 'Toner serum dengan Salicylic Acid + Niacinamide — membersihkan pori mendalam, mengontrol minyak, dan membantu mengurangi jerawat.',
                'description' => "Perawatan presisi untuk membantu mengatasi jerawat tanpa mengganggu keseimbangan kulit.\n\nJunso Acne Calming Toner Serum mengombinasikan Salicylic Acid dan Niacinamide untuk membersihkan pori-pori secara mendalam, mengontrol minyak berlebih, dan membantu mengurangi munculnya jerawat. Formula ringan dan cepat meresap, menenangkan kulit sekaligus menjaga fungsi perlindungan alaminya.\n\nKulit terasa lebih bersih, lebih stabil, dan lebih terkontrol.",
                'sku' => 'JUNSOTS',
                'barcode' => '8994578030014',
                'price' => 398000,
                'weight_grams' => 30,
                'length_cm' => 3.5,
                'width_cm' => 3.5,
                'height_cm' => 12.3,
            ],
            [
                'category' => 'acne-spot',
                'name' => 'Junso Acne Spot Treatment',
                'tagline' => 'Rapid Response Acne Care • High-Performance BHA Formula',
                'size_label' => '20 g / 0.71 oz',
                'short_description' => 'Perawatan terfokus formula BHA berperforma tinggi — merespons jerawat secara cepat dan presisi pada area bermasalah.',
                'description' => "Perawatan terfokus yang dirancang untuk merespons munculnya jerawat secara cepat dan presisi.\n\nJunso Acne Spot Treatment menggunakan formula BHA berperforma tinggi yang bekerja langsung menembus pori-pori untuk membantu mengurangi peradangan serta mendukung proses pemulihan kulit.\n\nTeksturnya ringan dan bekerja terarah pada area bermasalah — meredakan kemerahan tanpa membuat kulit sekitar terasa kering.",
                'sku' => 'JUNSOAS',
                'barcode' => '8994578040013',
                'price' => 249000,
                'weight_grams' => 20,
                'length_cm' => 2.5,
                'width_cm' => 2.5,
                'height_cm' => 12.3,
            ],
            [
                'category' => 'hair-cream',
                'name' => 'Junso Styling Hair Cream',
                'tagline' => 'Medium Hold • Clean Texture • Non-Greasy',
                'size_label' => '100 g / 3.53 oz',
                'short_description' => 'Krim styling medium hold dengan Jojoba Oil & Vitamin E — rambut tertata rapi dan natural tanpa kaku atau lengket.',
                'description' => "Krim styling rambut yang dirancang untuk grooming pria modern.\n\nJunso Styling Hair Cream memberikan medium hold yang fleksibel untuk membentuk dan mempertahankan gaya rambut dengan tampilan natural dan rapi. Diperkaya Jojoba Oil dan Vitamin E untuk menjaga kelembapan rambut sekaligus mengurangi frizz sepanjang hari — tidak hanya styling, tapi tetap merawat akar rambut.\n\nTekstur ringan, mudah diaplikasikan, dan tidak meninggalkan rasa lengket atau berminyak.",
                'sku' => 'JUNSOHC',
                'barcode' => '8994578050012',
                'price' => 289000,
                'weight_grams' => 100,
                'length_cm' => 4.5,
                'width_cm' => 4.5,
                'height_cm' => 14.5,
            ],
        ];

        foreach ($products as $data) {
            $product = Product::updateOrCreate(
                ['slug' => Str::slug($data['name'])],
                [
                    'category_id' => $categoryIds[$data['category']],
                    'name' => $data['name'],
                    'tagline' => $data['tagline'],
                    'short_description' => $data['short_description'],
                    'description' => $data['description'],
                    'is_active' => true,
                ]
            );

            ProductVariant::updateOrCreate(
                ['sku' => $data['sku']],
                [
                    'product_id' => $product->id,
                    'name' => $data['size_label'],
                    'barcode' => $data['barcode'],
                    'price' => $data['price'],          // integer rupiah
                    'weight_grams' => $data['weight_grams'],
                    'length_cm' => $data['length_cm'],
                    'width_cm' => $data['width_cm'],
                    'height_cm' => $data['height_cm'],
                    'stock' => 100,                      // stok awal placeholder — minta angka real ke klien
                    'is_default' => true,
                ]
            );
        }
    }
}
