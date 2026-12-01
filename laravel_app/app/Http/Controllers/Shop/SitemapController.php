<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    public function __invoke(): Response
    {
        $urls = [
            route('home'),
            route('shop'),
            route('club'),
            route('page', 'tentang'),
            route('page', 'kontak'),
            route('page', 'kebijakan-privasi'),
            route('page', 'syarat-ketentuan'),
            route('page', 'pengiriman-pengembalian'),
        ];

        foreach (Product::query()->where('is_active', true)->pluck('slug') as $slug) {
            $urls[] = route('products.show', $slug);
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach ($urls as $url) {
            $xml .= '  <url><loc>'.htmlspecialchars($url).'</loc></url>'."\n";
        }

        $xml .= '</urlset>';

        return response($xml, 200, ['Content-Type' => 'application/xml']);
    }
}
