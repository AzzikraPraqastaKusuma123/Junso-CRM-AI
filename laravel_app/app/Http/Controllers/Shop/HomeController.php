<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductCardResource;
use App\Models\Category;
use App\Models\Product;
use App\Services\SettingsService;
use App\Services\TestimonialService;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    public function __construct(
        private SettingsService $settings,
        private TestimonialService $testimonials,
    ) {}

    public function __invoke(): Response
    {
        $products = Product::query()
            ->active()
            ->with(['defaultVariant', 'category', 'images'])
            ->orderBy('id')
            ->get();

        $categories = Category::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        return Inertia::render('shop/home', [
            'lineup' => ProductCardResource::collection($products)->resolve(),
            'heroBanners' => $this->heroBanners(),
            'categories' => $categories,
            'testimonials' => $this->testimonials->published(),
        ]);
    }

    /**
     * Banner hero untuk carousel home. Kosong = home memakai hero brand bawaan.
     *
     * @return array<int, array{image_url: string, link: string|null}>
     */
    private function heroBanners(): array
    {
        $banners = [];

        foreach ((array) $this->settings->get('hero_banners') as $banner) {
            $path = is_array($banner) ? (string) ($banner['image'] ?? '') : '';

            if ($path === '') {
                continue;
            }

            $link = is_array($banner) ? ($banner['link'] ?? null) : null;

            $banners[] = [
                'image_url' => Storage::disk('public')->url($path),
                'link' => is_string($link) && $link !== '' ? $link : null,
            ];
        }

        return $banners;
    }
}
