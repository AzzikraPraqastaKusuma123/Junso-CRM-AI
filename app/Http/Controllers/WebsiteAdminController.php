<?php

namespace App\Http\Controllers;

use App\Services\JunsoWebAdminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use RuntimeException;

/**
 * Panel admin junso.id di CRM: verifikasi pembayaran, status pesanan, Skin Club,
 * isi produk, poin member, voucher, testimoni, halaman, dan pengaturan toko.
 * Fitur yang sudah ada di CRM, yaitu stok, harga, promo, resi, dan laporan, tidak diulang di sini.
 */
class WebsiteAdminController extends Controller
{
    private const TABS = ['pesanan', 'produk', 'skin-club', 'member', 'voucher', 'testimoni', 'halaman', 'pengaturan'];

    public function __construct(private readonly JunsoWebAdminService $web) {}

    public function index(Request $request): InertiaResponse
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : 'pesanan';
        $filters = [
            'status' => is_scalar($request->query('status')) ? (string) $request->query('status') : '',
            'q' => is_scalar($request->query('q')) ? mb_substr(trim((string) $request->query('q')), 0, 80) : '',
            'page' => max(1, (int) $request->query('page', 1)),
        ];
        if ($tab === 'pesanan' && ! $request->has('status')) {
            $filters['status'] = 'menunggu_verifikasi';
        }

        $summary = null;
        $data = null;
        $error = null;
        try {
            $summary = \Illuminate\Support\Facades\Cache::remember('web-admin:summary', 20, fn () => $this->web->get('/summary'));
            $data = match ($tab) {
                'pesanan' => $this->web->get('/orders', array_filter($filters)),
                'produk' => $this->web->get('/products', array_filter(['q' => $filters['q'], 'page' => $filters['page']])),
                'skin-club' => $this->web->get('/memberships', array_filter($filters)),
                'member' => $this->web->get('/members', array_filter(['q' => $filters['q'], 'page' => $filters['page']])),
                'voucher' => $this->web->get('/vouchers'),
                'testimoni' => $this->web->get('/testimonials'),
                'halaman' => $this->web->get('/pages'),
                'pengaturan' => $this->web->get('/settings'),
            };
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }

        return Inertia::render('website-admin/index', [
            'tab' => $tab,
            'filters' => $filters,
            'summary' => $summary,
            'data' => $data,
            'bridgeError' => $error,
        ]);
    }

    // ------------------------------------------------------------ Detail (JSON)

    public function show(Request $request, string $kind, int $id): JsonResponse
    {
        $path = match ($kind) {
            'pesanan' => "/orders/{$id}",
            'produk' => "/products/{$id}",
            'skin-club' => "/memberships/{$id}",
            'member' => "/members/{$id}",
            'voucher' => "/vouchers/{$id}",
            'halaman' => "/pages/{$id}",
            default => abort(404),
        };

        $query = $kind === 'voucher'
            ? array_filter([
                'q' => is_scalar($request->query('q')) ? (string) $request->query('q') : '',
                'status' => is_scalar($request->query('status')) ? (string) $request->query('status') : '',
                'page' => max(1, (int) $request->query('page', 1)),
            ])
            : [];

        try {
            return response()->json($this->web->get($path, $query));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function biteshipBalance(): JsonResponse
    {
        try {
            return response()->json($this->web->get('/settings/biteship-balance'));
        } catch (RuntimeException $e) {
            return response()->json(['available' => false, 'balance' => null, 'message' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------- File proxy

    public function proof(int $order, int $proof): Response
    {
        return $this->proxyFile("/orders/{$order}/proof/{$proof}", 'inline');
    }

    public function label(int $order): Response
    {
        return $this->proxyFile("/orders/{$order}/label", 'inline');
    }

    public function exportVoucher(int $batch): Response
    {
        return $this->proxyFile("/vouchers/{$batch}/export", 'attachment', "voucher-{$batch}.csv");
    }

    // ---------------------------------------------------------------- Pesanan

    public function acceptPayment(Request $request, int $order): RedirectResponse
    {
        $number = $this->orderNumber($request);

        return $this->act($request, "/orders/{$order}/accept", [], "Menerima pembayaran pesanan website {$number}");
    }

    public function rejectPayment(Request $request, int $order): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [
            'reason.required' => 'Tulis alasan penolakan. Alasan ini dikirim ke pelanggan.',
        ]);
        $number = $this->orderNumber($request);

        return $this->act($request, "/orders/{$order}/reject", $data, "Menolak pembayaran pesanan website {$number}: {$data['reason']}");
    }

    public function completeOrder(Request $request, int $order): RedirectResponse
    {
        return $this->act($request, "/orders/{$order}/complete", [], 'Menandai selesai pesanan website '.$this->orderNumber($request));
    }

    public function cancelOrder(Request $request, int $order): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $number = $this->orderNumber($request);
        $reason = trim((string) ($data['reason'] ?? ''));

        return $this->act($request, "/orders/{$order}/cancel", ['reason' => $reason], "Membatalkan pesanan website {$number}".($reason !== '' ? ": {$reason}" : ''));
    }

    // ----------------------------------------------------------------- Produk

    public function storeProduct(Request $request): RedirectResponse
    {
        [$data, $files] = $this->productData($request);

        return $this->act($request, '/products', $data, "Membuat produk website {$data['name']}", $files);
    }

    public function updateProduct(Request $request, int $product): RedirectResponse
    {
        [$data, $files] = $this->productData($request);

        return $this->act($request, "/products/{$product}", $data, "Mengubah produk website {$data['name']}", $files);
    }

    public function destroyProduct(Request $request, int $product): RedirectResponse
    {
        return $this->act($request, "/products/{$product}/delete", [], 'Menghapus produk website '.$this->safeName($request));
    }

    // ------------------------------------------------------ Member dan Skin Club

    public function adjustPoints(Request $request, int $member): RedirectResponse
    {
        $data = $request->validate([
            'points' => ['required', 'integer', 'not_in:0', 'between:-1000000,1000000'],
            'note' => ['required', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:120'],
        ], ['points.not_in' => 'Jumlah poin tidak boleh nol.']);
        $name = $data['name'] ?? 'member';
        $points = (int) $data['points'];

        return $this->act($request, "/members/{$member}/points", ['points' => $points, 'note' => $data['note']],
            ($points > 0 ? "Menambah {$points}" : 'Mengurangi '.abs($points))." poin {$name}: {$data['note']}");
    }

    public function activateMembership(Request $request, int $membership): RedirectResponse
    {
        $name = $this->safeName($request);

        return $this->act($request, "/memberships/{$membership}/activate", [], "Mengaktifkan Skin Club {$name}");
    }

    public function rejectMembership(Request $request, int $membership): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], [
            'reason.required' => 'Tulis alasan penolakan. Alasan ini dikirim ke pendaftar.',
        ]);
        $name = $this->safeName($request);

        return $this->act($request, "/memberships/{$membership}/reject", ['reason' => $data['reason']], "Menolak pendaftaran Skin Club {$name}");
    }

    // ---------------------------------------------------------------- Voucher

    public function storeVoucher(Request $request): RedirectResponse
    {
        $data = $this->voucherData($request, true);

        return $this->act($request, '/vouchers', $data, "Membuat batch voucher {$data['name']}");
    }

    public function updateVoucher(Request $request, int $batch): RedirectResponse
    {
        $data = $this->voucherData($request, false);

        return $this->act($request, "/vouchers/{$batch}", $data, "Mengubah batch voucher {$data['name']}");
    }

    public function destroyVoucher(Request $request, int $batch): RedirectResponse
    {
        return $this->act($request, "/vouchers/{$batch}/delete", [], 'Menghapus batch voucher '.$this->safeName($request));
    }

    public function importVoucherCodes(Request $request, int $batch): RedirectResponse
    {
        $data = $request->validate([
            'codes' => ['required', 'string', 'max:200000'],
            'partner' => ['nullable', 'string', 'max:120'],
        ], ['codes.required' => 'Tempel minimal satu kode voucher.']);

        return $this->act($request, "/vouchers/{$batch}/codes", $data, 'Menambah kode ke batch voucher '.$this->safeName($request));
    }

    public function destroyVoucherCode(Request $request, int $batch, int $voucher): RedirectResponse
    {
        $code = mb_substr((string) $request->input('code', ''), 0, 60);

        return $this->act($request, "/vouchers/{$batch}/codes/{$voucher}/delete", [], "Menghapus kode voucher {$code}");
    }

    // -------------------------------------------------------------- Testimoni

    public function storeTestimonial(Request $request): RedirectResponse
    {
        [$data, $files] = $this->testimonialData($request);

        return $this->act($request, '/testimonials', $data, "Membuat testimoni {$data['author']}", $files);
    }

    public function updateTestimonial(Request $request, int $testimonial): RedirectResponse
    {
        [$data, $files] = $this->testimonialData($request);

        return $this->act($request, "/testimonials/{$testimonial}", $data, "Mengubah testimoni {$data['author']}", $files);
    }

    public function destroyTestimonial(Request $request, int $testimonial): RedirectResponse
    {
        return $this->act($request, "/testimonials/{$testimonial}/delete", [], 'Menghapus testimoni '.$this->safeName($request));
    }

    // --------------------------------------------------------- Halaman statis

    public function storePage(Request $request): RedirectResponse
    {
        [$data, $files] = $this->pageData($request);

        return $this->act($request, '/pages', $data, "Membuat halaman website {$data['title']}", $files);
    }

    public function updatePage(Request $request, int $page): RedirectResponse
    {
        [$data, $files] = $this->pageData($request);

        return $this->act($request, "/pages/{$page}", $data, "Mengubah halaman website {$data['title']}", $files);
    }

    public function destroyPage(Request $request, int $page): RedirectResponse
    {
        return $this->act($request, "/pages/{$page}/delete", [], 'Menghapus halaman website '.$this->safeName($request));
    }

    // --------------------------------------------------------- Pengaturan toko

    public function updateSettings(Request $request): RedirectResponse
    {
        $request->validate([
            'settings' => ['required', 'array'],
            'settings.bank_accounts' => ['nullable', 'array', 'max:10'],
        ]);
        // validated() hanya membawa kunci yang punya aturan, jadi isian lain seperti nomor telepon toko ikut hilang.
        // Seluruh isian pengaturan diteruskan; aturan di atas tetap menjaga bentuk rekening bank.
        $settings = (array) $request->input('settings', []);

        return $this->act($request, '/settings', $settings, 'Mengubah pengaturan toko junso.id');
    }

    public function updateBranding(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'brand_name' => ['required', 'string', 'max:60'],
            'seo_title' => ['nullable', 'string', 'max:70'],
            'seo_meta_description' => ['nullable', 'string', 'max:200'],
            'remove_logo' => ['boolean'],
            'remove_favicon' => ['boolean'],
            'remove_share_image' => ['boolean'],
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'favicon' => ['nullable', 'file', 'mimes:png,ico', 'max:512'],
            'share_image' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);
        $body = [
            'brand_name' => $data['brand_name'],
            'seo_title' => $data['seo_title'] ?? null,
            'seo_meta_description' => $data['seo_meta_description'] ?? null,
            'remove_logo' => $request->boolean('remove_logo'),
            'remove_favicon' => $request->boolean('remove_favicon'),
            'remove_share_image' => $request->boolean('remove_share_image'),
        ];

        return $this->act($request, '/settings/branding', $body, 'Mengubah branding website junso.id', $this->filesOnly($request, ['logo', 'favicon', 'share_image']));
    }

    public function updateBanners(Request $request): RedirectResponse
    {
        $request->validate([
            'banners' => ['nullable', 'array', 'max:10'],
            'banners.*.image' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
            'banners.*.image_path' => ['nullable', 'string', 'max:255'],
            'banners.*.link' => ['nullable', 'string', 'max:500'],
        ]);
        $banners = [];
        foreach (array_values((array) $request->input('banners', [])) as $row) {
            $banners[] = [
                'image_path' => is_array($row) ? ($row['image_path'] ?? null) : null,
                'link' => is_array($row) ? ($row['link'] ?? null) : null,
            ];
        }
        $files = array_filter(
            JunsoWebAdminService::flattenFiles($request->allFiles()),
            fn (string $key): bool => preg_match('/^banners\.[0-9]+\.image$/', $key) === 1,
            ARRAY_FILTER_USE_KEY,
        );

        return $this->act($request, '/settings/banners', ['banners' => $banners], 'Mengubah banner depan website junso.id', $files);
    }

    // ---------------------------------------------------------------- Bantuan

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, UploadedFile>  $files
     */
    private function act(Request $request, string $path, array $body, string $activity, array $files = []): RedirectResponse
    {
        try {
            $result = $this->web->post($path, $body, $files);
        } catch (RuntimeException $e) {
            $request->attributes->set('activity_skip', true);

            return back()->with('error', $e->getMessage());
        }

        $request->attributes->set('activity_message', mb_substr($activity, 0, 900));

        return back()->with('success', (string) ($result['message'] ?? 'Tersimpan di junso.id.'));
    }

    private function proxyFile(string $path, string $disposition, ?string $filename = null): Response
    {
        try {
            $res = $this->web->raw($path);
        } catch (RuntimeException $e) {
            abort(502, $e->getMessage());
        }

        $type = (string) ($res->header('Content-Type') ?: 'application/octet-stream');
        $headers = [
            'Content-Type' => $type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($filename !== null) {
            $headers['Content-Disposition'] = "{$disposition}; filename=\"{$filename}\"";
        }
        if (str_starts_with($type, 'text/html')) {
            // Label resi: halaman cetak mandiri dari junso.id, tanpa skrip dari luar.
            $headers['Content-Security-Policy'] = "sandbox allow-scripts allow-modals; default-src 'none'; style-src 'unsafe-inline' *; img-src * data:; font-src *; script-src 'unsafe-inline'";
        }

        return response($res->body(), 200, $headers);
    }

    private function orderNumber(Request $request): string
    {
        $number = mb_substr(trim((string) $request->input('order_number', '')), 0, 40);

        return $number !== '' ? "#{$number}" : '';
    }

    private function safeName(Request $request): string
    {
        return mb_substr(trim((string) $request->input('name', '')), 0, 120);
    }

    /** @return array<string, mixed> */
    private function voucherData(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'min_purchase' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'is_active' => ['boolean'],
            'codes' => ['nullable', 'string', 'max:200000'],
            'partner' => ['nullable', 'string', 'max:120'],
        ], [
            'name.required' => 'Isi nama batch voucher.',
            'amount.required' => 'Isi nominal potongan.',
        ]);
        $data['is_active'] = $request->boolean('is_active');
        $data['min_purchase'] = (int) ($data['min_purchase'] ?? 0);
        if (! $creating) {
            unset($data['codes'], $data['partner']);
        }

        return $data;
    }

    /** @return array{0: array<string, mixed>, 1: array<string, UploadedFile>} */
    private function testimonialData(Request $request): array
    {
        $data = $request->validate([
            'author' => ['required', 'string', 'max:120'],
            'product_caption' => ['nullable', 'string', 'max:200'],
            'quote' => ['required', 'string', 'max:1000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['boolean'],
            'before' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
            'after' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
            'before_path' => ['nullable', 'string', 'max:255'],
            'after_path' => ['nullable', 'string', 'max:255'],
            'remove_before' => ['boolean'],
            'remove_after' => ['boolean'],
        ], ['author.required' => 'Isi nama pemberi testimoni.', 'quote.required' => 'Isi kutipan testimoni.']);

        $body = [
            'author' => $data['author'],
            'product_caption' => $data['product_caption'] ?? null,
            'quote' => $data['quote'],
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => $request->boolean('is_active'),
            'before_path' => $data['before_path'] ?? null,
            'after_path' => $data['after_path'] ?? null,
            'remove_before' => $request->boolean('remove_before'),
            'remove_after' => $request->boolean('remove_after'),
        ];

        return [$body, $this->filesOnly($request, ['before', 'after'])];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, UploadedFile>} */
    private function pageData(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:150', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
            'banner' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
            'banner_path' => ['nullable', 'string', 'max:255'],
            'remove_banner' => ['boolean'],
            'blocks' => ['nullable', 'array', 'max:50'],
            'blocks.*.type' => ['required', 'string', 'in:heading,paragraph,image,button'],
            'blocks.*.text' => ['nullable', 'string', 'max:5000'],
            'blocks.*.level' => ['nullable', 'integer', 'in:2,3'],
            'blocks.*.alt' => ['nullable', 'string', 'max:255'],
            'blocks.*.label' => ['nullable', 'string', 'max:120'],
            'blocks.*.url' => ['nullable', 'string', 'max:500'],
            'blocks.*.path' => ['nullable', 'string', 'max:255'],
            'blocks.*.file' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
        ], [
            'title.required' => 'Isi judul halaman.',
            'slug.required' => 'Isi alamat halaman.',
            'slug.regex' => 'Alamat halaman hanya huruf kecil, angka, dan tanda minus. Contoh: tentang-kami',
        ]);

        $blocks = [];
        foreach (array_values((array) ($data['blocks'] ?? [])) as $block) {
            $blocks[] = array_filter([
                'type' => $block['type'],
                'text' => $block['text'] ?? null,
                'level' => isset($block['level']) ? (int) $block['level'] : null,
                'alt' => $block['alt'] ?? null,
                'label' => $block['label'] ?? null,
                'url' => $block['url'] ?? null,
                'path' => $block['path'] ?? null,
            ], fn ($v) => $v !== null);
        }

        $body = [
            'title' => $data['title'],
            'slug' => $data['slug'],
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'is_active' => $request->boolean('is_active'),
            'banner_path' => $data['banner_path'] ?? null,
            'remove_banner' => $request->boolean('remove_banner'),
            'blocks' => $blocks,
        ];

        $files = array_filter(
            JunsoWebAdminService::flattenFiles($request->allFiles()),
            fn (string $key): bool => $key === 'banner' || preg_match('/^blocks\.[0-9]+\.file$/', $key) === 1,
            ARRAY_FILTER_USE_KEY,
        );

        return [$body, $files];
    }

    /**
     * Isi produk, varian, dan foto. Harga dan stok hanya dipakai untuk varian
     * baru; varian lama tetap memakai harga dan stok terkini di junso.id,
     * yang diatur dari menu Stok dan Harga CRM.
     *
     * @return array{0: array<string, mixed>, 1: array<string, UploadedFile>}
     */
    private function productData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'tagline' => ['nullable', 'string', 'max:255'],
            'short_description' => ['nullable', 'string', 'max:1000'],
            'description' => ['nullable', 'string', 'max:5000'],
            'how_to_use' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['boolean'],
            'default_variant_index' => ['required', 'integer', 'min:0'],
            'variants' => ['required', 'array', 'min:1', 'max:30'],
            'variants.*.id' => ['nullable', 'integer', 'min:1'],
            'variants.*.name' => ['nullable', 'string', 'max:255'],
            'variants.*.sku' => ['required', 'string', 'max:100', 'distinct'],
            'variants.*.barcode' => ['nullable', 'string', 'max:50'],
            'variants.*.price' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'variants.*.stock' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'variants.*.weight_grams' => ['required', 'integer', 'min:1', 'max:100000'],
            'variants.*.length_cm' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'variants.*.width_cm' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'variants.*.height_cm' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'variants.*.is_active' => ['boolean'],
            'images' => ['nullable', 'array', 'max:8'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_image_ids' => ['nullable', 'array', 'max:50'],
            'remove_image_ids.*' => ['integer', 'min:1'],
        ], [
            'name.required' => 'Isi nama produk.',
            'variants.required' => 'Produk wajib punya minimal satu varian.',
            'variants.*.sku.required' => 'Isi SKU setiap varian.',
            'variants.*.sku.distinct' => 'SKU antar varian tidak boleh sama.',
            'variants.*.weight_grams.required' => 'Isi berat setiap varian dalam gram.',
            'images.max' => 'Maksimal 8 foto sekali simpan.',
        ]);

        $variants = [];
        foreach (array_values($data['variants']) as $i => $variant) {
            $isNew = empty($variant['id']);
            if ($isNew && (! isset($variant['price']) || ! isset($variant['stock']))) {
                throw ValidationException::withMessages([
                    "variants.{$i}.price" => 'Isi harga dan stok awal untuk varian baru.',
                ]);
            }
            $row = [
                'name' => $variant['name'] ?? null,
                'sku' => trim($variant['sku']),
                'barcode' => $variant['barcode'] ?? null,
                'price' => (int) ($variant['price'] ?? 0),
                'stock' => (int) ($variant['stock'] ?? 0),
                'weight_grams' => (int) $variant['weight_grams'],
                'length_cm' => $variant['length_cm'] ?? null,
                'width_cm' => $variant['width_cm'] ?? null,
                'height_cm' => $variant['height_cm'] ?? null,
                'is_active' => (bool) ($variant['is_active'] ?? true),
            ];
            if (! $isNew) {
                $row = ['id' => (int) $variant['id']] + $row;
            }
            $variants[] = $row;
        }

        if ((int) $data['default_variant_index'] >= count($variants)) {
            throw ValidationException::withMessages(['default_variant_index' => 'Pilih varian utama yang ada.']);
        }

        $body = [
            'name' => $data['name'],
            'slug' => filled($data['slug'] ?? null) ? $data['slug'] : null,
            'category_id' => $data['category_id'] ?? null,
            'tagline' => $data['tagline'] ?? null,
            'short_description' => $data['short_description'] ?? null,
            'description' => $data['description'] ?? null,
            'how_to_use' => $data['how_to_use'] ?? null,
            'is_active' => $request->boolean('is_active'),
            'default_variant_index' => (int) $data['default_variant_index'],
            'variants' => $variants,
            'remove_image_ids' => array_values(array_map('intval', $data['remove_image_ids'] ?? [])),
        ];

        $files = [];
        $index = 0;
        foreach ((array) $request->file('images', []) as $file) {
            if ($file instanceof UploadedFile && $file->isValid()) {
                $files["images.{$index}"] = $file;
                $index++;
            }
        }

        return [$body, $files];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, UploadedFile>
     */
    private function filesOnly(Request $request, array $keys): array
    {
        $files = [];
        foreach ($keys as $key) {
            $file = $request->file($key);
            if ($file instanceof UploadedFile && $file->isValid()) {
                $files[$key] = $file;
            }
        }

        return $files;
    }
}
