<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Pembuatan & pembaruan produk beserta varian dan foto. Generik — tidak ada
 * asumsi single-variant di sini (CLAUDE.md "Reusability"). Uang integer rupiah,
 * berat gram, dimensi cm.
 */
class ProductService
{
    private const IMAGE_DISK = 'public';

    private const IMAGE_DIR = 'products';

    public function __construct(private ImageOptimizer $optimizer) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $variants
     * @param  array<int, UploadedFile>  $images
     */
    public function create(array $attributes, array $variants, int $defaultIndex, array $images): Product
    {
        return DB::transaction(function () use ($attributes, $variants, $defaultIndex, $images): Product {
            $attributes['slug'] = $this->uniqueSlug($attributes['slug'] ?? null, $attributes['name']);

            $product = Product::query()->create($attributes);

            $this->syncVariants($product, $variants, $defaultIndex);
            $this->addImages($product, $images);

            return $product;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $variants
     * @param  array<int, UploadedFile>  $newImages
     * @param  array<int, int>  $removeImageIds
     */
    public function update(
        Product $product,
        array $attributes,
        array $variants,
        int $defaultIndex,
        array $newImages,
        array $removeImageIds,
    ): void {
        DB::transaction(function () use ($product, $attributes, $variants, $defaultIndex, $newImages, $removeImageIds): void {
            $attributes['slug'] = $this->uniqueSlug($attributes['slug'] ?? null, $attributes['name'], $product->id);

            $product->update($attributes);

            $this->syncVariants($product, $variants, $defaultIndex);
            $this->removeImages($product, $removeImageIds);
            $this->addImages($product, $newImages);
        });
    }

    public function delete(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            foreach ($product->images as $image) {
                Storage::disk(self::IMAGE_DISK)->delete($image->path);
            }

            // Varian & foto ikut terhapus (cascade FK); snapshot order_item aman
            // karena foreign key-nya nullOnDelete (business-rules §1).
            $product->delete();
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $variants
     */
    private function syncVariants(Product $product, array $variants, int $defaultIndex): void
    {
        $keptIds = [];

        foreach (array_values($variants) as $index => $data) {
            // Form multipart mengirim nilai sebagai string — koersi ke tipe asli.
            $data['price'] = (int) $data['price'];
            $data['weight_grams'] = (int) $data['weight_grams'];
            $data['stock'] = (int) $data['stock'];
            $data['is_active'] = filter_var($data['is_active'] ?? true, FILTER_VALIDATE_BOOL);
            $data['is_default'] = $index === $defaultIndex;

            foreach (['length_cm', 'width_cm', 'height_cm'] as $dimension) {
                $data[$dimension] = ($data[$dimension] ?? null) === null || $data[$dimension] === ''
                    ? null
                    : (float) $data[$dimension];
            }

            $id = $data['id'] ?? null;
            unset($data['id']);

            $variant = $id !== null
                ? $product->variants()->whereKey($id)->first()
                : null;

            if ($variant !== null) {
                $variant->update($data);
            } else {
                $variant = $product->variants()->create($data);
            }

            $keptIds[] = $variant->id;
        }

        // Hapus varian yang dihilangkan dari form
        $product->variants()->whereNotIn('id', $keptIds)->delete();
    }

    /**
     * @param  array<int, UploadedFile>  $images
     */
    private function addImages(Product $product, array $images): void
    {
        if ($images === []) {
            return;
        }

        $nextOrder = (int) $product->images()->max('sort_order') + 1;

        foreach ($images as $file) {
            // Optimasi: perkecil ke maks 1280px + WebP kualitas 72 (hemat ruang).
            $path = $this->optimizer->optimizeAndStore($file, self::IMAGE_DISK, self::IMAGE_DIR, 1280, 72);

            $product->images()->create([
                'path' => $path,
                'alt' => $product->name,
                'sort_order' => $nextOrder++,
            ]);
        }
    }

    /**
     * @param  array<int, int>  $removeImageIds
     */
    private function removeImages(Product $product, array $removeImageIds): void
    {
        if ($removeImageIds === []) {
            return;
        }

        $images = $product->images()->whereIn('id', $removeImageIds)->get();

        foreach ($images as $image) {
            Storage::disk(self::IMAGE_DISK)->delete($image->path);
            $image->delete();
        }
    }

    private function uniqueSlug(?string $slug, string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($slug !== null && $slug !== '' ? $slug : $name);
        $candidate = $base === '' ? 'produk' : $base;
        $suffix = 2;

        while (Product::query()
            ->where('slug', $candidate)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $candidate = $base.'-'.$suffix++;
        }

        return $candidate;
    }
}
