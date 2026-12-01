<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SavePageRequest;
use App\Models\Page;
use App\Services\PageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CRUD halaman statis kustom (CMS sederhana). Halaman dibuat admin dengan URL
 * kustom di root (/{slug}) dan tidak muncul di navigasi storefront.
 */
class PageController extends Controller
{
    public function __construct(private PageService $pages) {}

    public function index(): Response
    {
        $pages = Page::query()
            ->latest()
            ->get()
            ->map(fn (Page $page): array => [
                'id' => $page->id,
                'title' => $page->title,
                'slug' => $page->slug,
                'is_active' => $page->is_active,
                'updated_at' => $page->updated_at?->format('d M Y'),
            ]);

        return Inertia::render('admin/pages/index', ['pages' => $pages]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/pages/form', ['page' => null]);
    }

    public function store(SavePageRequest $request): RedirectResponse
    {
        $this->pages->save($request);

        return redirect()
            ->route('admin.pages.index')
            ->with('success', 'Halaman berhasil dibuat.');
    }

    public function edit(Page $page): Response
    {
        return Inertia::render('admin/pages/form', [
            'page' => $this->payload($page),
        ]);
    }

    public function update(SavePageRequest $request, Page $page): RedirectResponse
    {
        $this->pages->save($request, $page);

        return redirect()
            ->route('admin.pages.index')
            ->with('success', 'Halaman berhasil diperbarui.');
    }

    public function destroy(Page $page): RedirectResponse
    {
        $this->pages->delete($page);

        return back()->with('success', 'Halaman dihapus.');
    }

    /**
     * Bentuk halaman untuk form edit — sertakan URL banner & gambar blok.
     *
     * @return array<string, mixed>
     */
    private function payload(Page $page): array
    {
        return [
            'id' => $page->id,
            'title' => $page->title,
            'slug' => $page->slug,
            'meta_title' => $page->meta_title,
            'meta_description' => $page->meta_description,
            'is_active' => $page->is_active,
            'banner_path' => $page->banner_path,
            'banner_url' => $page->banner_path
                ? Storage::disk('public')->url($page->banner_path)
                : null,
            'blocks' => array_map(function (array $block): array {
                if (($block['type'] ?? '') === 'image' && ! empty($block['path'])) {
                    $block['url'] = Storage::disk('public')->url($block['path']);
                }

                return $block;
            }, (array) $page->blocks),
        ];
    }
}
