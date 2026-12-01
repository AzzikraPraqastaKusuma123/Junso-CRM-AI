<?php

namespace App\Services;

use App\Http\Requests\SaveTestimonialRequest;
use App\Models\Testimonial;
use Illuminate\Support\Facades\Storage;

/**
 * Logika simpan testimoni: unggah/optimasi foto before & after (crop rasio 3:4
 * agar sejajar rapi seperti desain), lalu bersihkan file lama yang tak dipakai.
 */
class TestimonialService
{
    private const DISK = 'public';

    private const DIR = 'testimonials';

    // Rasio potret 3:4 — kedua foto selalu sejajar walau ukuran asli beda.
    private const WIDTH = 600;

    private const HEIGHT = 800;

    public function __construct(private ImageOptimizer $optimizer) {}

    public function save(SaveTestimonialRequest $request, ?Testimonial $testimonial = null): Testimonial
    {
        $oldImages = $this->imagePaths($testimonial);

        $attributes = [
            'author' => $request->validated('author'),
            'product_caption' => $request->validated('product_caption'),
            'quote' => $request->validated('quote'),
            'sort_order' => (int) $request->validated('sort_order', 0),
            'is_active' => $request->boolean('is_active'),
            'before_path' => $this->resolvePhoto($request, 'before', $testimonial?->before_path),
            'after_path' => $this->resolvePhoto($request, 'after', $testimonial?->after_path),
        ];

        if ($testimonial) {
            $testimonial->update($attributes);
        } else {
            $testimonial = Testimonial::create($attributes);
        }

        $this->deleteUnused($oldImages, $this->imagePaths($testimonial));

        return $testimonial;
    }

    /**
     * Testimoni aktif untuk storefront (home & club), siap dikirim ke Inertia.
     * Storefront menjadikannya slider bila lebih dari 3 entri.
     *
     * @return array<int, array{id:int, author:string, product_caption:string|null, quote:string, before_url:string|null, after_url:string|null}>
     */
    public function published(): array
    {
        return Testimonial::query()
            ->active()
            ->ordered()
            ->get()
            ->map(fn (Testimonial $t): array => [
                'id' => $t->id,
                'author' => $t->author,
                'product_caption' => $t->product_caption,
                'quote' => $t->quote,
                'before_url' => $this->url($t->before_path),
                'after_url' => $this->url($t->after_path),
            ])
            ->all();
    }

    private function url(?string $path): ?string
    {
        return $path ? Storage::disk(self::DISK)->url($path) : null;
    }

    public function delete(Testimonial $testimonial): void
    {
        foreach ($this->imagePaths($testimonial) as $path) {
            Storage::disk(self::DISK)->delete($path);
        }

        $testimonial->delete();
    }

    /**
     * Foto: file baru menggantikan; remove_{field} mengosongkan; selain itu
     * pertahankan yang lama. Crop ke 3:4 (coverDown) agar rapi seperti banner.
     */
    private function resolvePhoto(SaveTestimonialRequest $request, string $field, ?string $current): ?string
    {
        if ($file = $request->file($field)) {
            return $this->optimizer->coverAndStore($file, self::DISK, self::DIR, self::WIDTH, self::HEIGHT, 80);
        }

        if ($request->boolean("remove_{$field}")) {
            return null;
        }

        return $current;
    }

    /**
     * @return array<int, string>
     */
    private function imagePaths(?Testimonial $testimonial): array
    {
        if (! $testimonial) {
            return [];
        }

        return array_values(array_filter([
            $testimonial->before_path,
            $testimonial->after_path,
        ]));
    }

    /**
     * @param  array<int, string>  $old
     * @param  array<int, string>  $new
     */
    private function deleteUnused(array $old, array $new): void
    {
        foreach (array_diff($old, $new) as $path) {
            if ($path !== '') {
                Storage::disk(self::DISK)->delete($path);
            }
        }
    }
}
