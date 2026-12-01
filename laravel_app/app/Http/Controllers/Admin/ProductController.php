<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\ProductService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function __construct(private ProductService $products) {}

    public function index(): Response
    {
        $products = Product::query()
            ->with(['category:id,name', 'defaultVariant'])
            ->withCount('images')
            ->latest()
            ->paginate(15)
            ->through(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'category' => $product->category?->name,
                'price' => $product->defaultVariant?->price,
                'stock' => (int) $product->variants()->sum('stock'),
                'is_active' => $product->is_active,
                'image_count' => $product->images_count,
            ]);

        return Inertia::render('admin/products/index', ['products' => $products]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/products/form', [
            'product' => null,
            'categories' => $this->categories(),
        ]);
    }

    public function store(SaveProductRequest $request): RedirectResponse
    {
        $this->products->create(
            $this->attributes($request),
            $request->validated('variants'),
            (int) $request->validated('default_variant_index'),
            $request->file('images', []),
        );

        return redirect()
            ->route('admin.products.index')
            ->with('success', 'Produk berhasil dibuat.');
    }

    public function edit(Product $product): Response
    {
        $product->load(['variants', 'images']);

        return Inertia::render('admin/products/form', [
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'category_id' => $product->category_id,
                'tagline' => $product->tagline,
                'short_description' => $product->short_description,
                'description' => $product->description,
                'how_to_use' => $product->how_to_use,
                'is_active' => $product->is_active,
                'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'sku' => $variant->sku,
                    'barcode' => $variant->barcode,
                    'price' => $variant->price,
                    'weight_grams' => $variant->weight_grams,
                    'length_cm' => $variant->length_cm,
                    'width_cm' => $variant->width_cm,
                    'height_cm' => $variant->height_cm,
                    'stock' => $variant->stock,
                    'is_default' => $variant->is_default,
                    'is_active' => $variant->is_active,
                ])->all(),
                'images' => $product->images->map(fn (ProductImage $image): array => [
                    'id' => $image->id,
                    'url' => Storage::disk('public')->url($image->path),
                    'alt' => $image->alt,
                ])->all(),
            ],
            'categories' => $this->categories(),
        ]);
    }

    public function update(SaveProductRequest $request, Product $product): RedirectResponse
    {
        $this->products->update(
            $product,
            $this->attributes($request),
            $request->validated('variants'),
            (int) $request->validated('default_variant_index'),
            $request->file('images', []),
            $request->validated('remove_image_ids', []),
        );

        return redirect()
            ->route('admin.products.index')
            ->with('success', 'Produk berhasil diperbarui.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $this->products->delete($product);

        return back()->with('success', 'Produk dihapus.');
    }

    /**
     * Atribut produk (tanpa varian/gambar) dari request tervalidasi.
     *
     * @return array<string, mixed>
     */
    private function attributes(SaveProductRequest $request): array
    {
        return [
            'name' => $request->validated('name'),
            'slug' => $request->validated('slug'),
            'category_id' => $request->validated('category_id'),
            'tagline' => $request->validated('tagline'),
            'short_description' => $request->validated('short_description'),
            'description' => $request->validated('description'),
            'how_to_use' => $request->validated('how_to_use'),
            'is_active' => $request->boolean('is_active'),
        ];
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function categories(): array
    {
        return Category::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Category $category): array => [
                'id' => $category->id,
                'name' => $category->name,
            ])
            ->all();
    }
}
