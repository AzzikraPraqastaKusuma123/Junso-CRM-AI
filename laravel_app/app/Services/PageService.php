<?php

namespace App\Services;

use App\Http\Requests\SavePageRequest;
use App\Models\Page;
use Illuminate\Support\Facades\Storage;

/**
 * Logika simpan halaman statis kustom: unggah/optimasi banner & gambar blok,
 * normalisasi blok konten, dan bersihkan file lama yang tak lagi dipakai.
 *
 * Bentuk blok yang disimpan (JSON kolom `blocks`):
 *   heading   → {type, level: 2|3, text}
 *   paragraph → {type, text}
 *   image     → {type, path, alt}
 *   button    → {type, label, url}
 */
class PageService
{
    private const DISK = 'public';

    private const BANNER_DIR = 'pages/banners';

    private const BLOCK_DIR = 'pages/blocks';

    public function __construct(private ImageOptimizer $optimizer) {}

    public function save(SavePageRequest $request, ?Page $page = null): Page
    {
        $oldImages = $this->imagePaths($page);

        $attributes = [
            'title' => $request->validated('title'),
            'slug' => $request->validated('slug'),
            'meta_title' => $request->validated('meta_title'),
            'meta_description' => $request->validated('meta_description'),
            'is_active' => $request->boolean('is_active'),
            'banner_path' => $this->resolveBanner($request, $page),
            'blocks' => $this->resolveBlocks($request),
        ];

        if ($page) {
            $page->update($attributes);
        } else {
            $page = Page::create($attributes);
        }

        $this->deleteUnused($oldImages, $this->imagePaths($page));

        return $page;
    }

    public function delete(Page $page): void
    {
        foreach ($this->imagePaths($page) as $path) {
            Storage::disk(self::DISK)->delete($path);
        }

        $page->delete();
    }

    /**
     * Banner: file baru menggantikan; remove_banner mengosongkan; selain itu
     * pertahankan yang lama (rasio 16:6 agar selalu rapi, seperti hero banner).
     */
    private function resolveBanner(SavePageRequest $request, ?Page $page): ?string
    {
        if ($file = $request->file('banner')) {
            return $this->optimizer->coverAndStore($file, self::DISK, self::BANNER_DIR, 1600, 600, 80);
        }

        if ($request->boolean('remove_banner')) {
            return null;
        }

        return $page?->banner_path;
    }

    /**
     * Normalkan blok dari request: unggah gambar baru, buang blok kosong, dan
     * simpan hanya field yang relevan per tipe. Kunci $index dipakai untuk
     * mencocokkan file unggahan (blocks.{index}.file).
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveBlocks(SavePageRequest $request): array
    {
        $blocks = (array) $request->validated('blocks', []);
        $clean = [];

        foreach ($blocks as $index => $block) {
            if (! is_array($block)) {
                continue;
            }

            $type = (string) ($block['type'] ?? '');

            $resolved = match ($type) {
                'heading' => $this->headingBlock($block),
                'paragraph' => $this->paragraphBlock($block),
                'image' => $this->imageBlock($block, $request, $index),
                'button' => $this->buttonBlock($block),
                default => null,
            };

            if ($resolved !== null) {
                $clean[] = $resolved;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    private function headingBlock(array $block): ?array
    {
        $text = trim((string) ($block['text'] ?? ''));

        if ($text === '') {
            return null;
        }

        return [
            'type' => 'heading',
            'level' => ((int) ($block['level'] ?? 2)) === 3 ? 3 : 2,
            'text' => $text,
        ];
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    private function paragraphBlock(array $block): ?array
    {
        $text = trim((string) ($block['text'] ?? ''));

        return $text === '' ? null : ['type' => 'paragraph', 'text' => $text];
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    private function imageBlock(array $block, SavePageRequest $request, int|string $index): ?array
    {
        $file = $request->file("blocks.{$index}.file");

        $path = $file
            ? $this->optimizer->optimizeAndStore($file, self::DISK, self::BLOCK_DIR, 1600, 78)
            : trim((string) ($block['path'] ?? ''));

        if ($path === '') {
            return null;
        }

        return ['type' => 'image', 'path' => $path, 'alt' => trim((string) ($block['alt'] ?? ''))];
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    private function buttonBlock(array $block): ?array
    {
        $label = trim((string) ($block['label'] ?? ''));
        $url = trim((string) ($block['url'] ?? ''));

        if ($label === '' || $url === '') {
            return null;
        }

        return ['type' => 'button', 'label' => $label, 'url' => $url];
    }

    /**
     * Semua path gambar yang dipakai halaman (banner + blok gambar).
     *
     * @return array<int, string>
     */
    private function imagePaths(?Page $page): array
    {
        if (! $page) {
            return [];
        }

        $paths = [];

        if ($page->banner_path) {
            $paths[] = $page->banner_path;
        }

        foreach ((array) $page->blocks as $block) {
            if (($block['type'] ?? '') === 'image' && ! empty($block['path'])) {
                $paths[] = (string) $block['path'];
            }
        }

        return $paths;
    }

    /**
     * Hapus file gambar lama yang tidak lagi dipakai setelah simpan.
     *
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
