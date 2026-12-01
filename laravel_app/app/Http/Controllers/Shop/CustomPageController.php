<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Page;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tampilan publik halaman statis kustom. Diakses lewat URL root /{slug}
 * (route fallback satu-segmen, terdaftar paling akhir di web.php). Hanya
 * halaman aktif yang tampil — selain itu 404.
 */
class CustomPageController extends Controller
{
    public function __invoke(string $slug): Response
    {
        $page = Page::query()->active()->where('slug', $slug)->firstOrFail();

        $blocks = array_map(function (array $block): array {
            if (($block['type'] ?? '') === 'image' && ! empty($block['path'])) {
                $block['url'] = Storage::disk('public')->url($block['path']);
            }

            return $block;
        }, (array) $page->blocks);

        return Inertia::render('static/custom-page', [
            'page' => [
                'title' => $page->title,
                'slug' => $page->slug,
                'meta_title' => $page->meta_title,
                'meta_description' => $page->meta_description,
                'banner_url' => $page->banner_path
                    ? Storage::disk('public')->url($page->banner_path)
                    : null,
                'blocks' => $blocks,
            ],
        ]);
    }
}
