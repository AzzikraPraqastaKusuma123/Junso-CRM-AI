<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- SEO & pratinjau share (Open Graph / Twitter). Nilai dari Pengaturan →
             Branding (tabel settings); halaman SPA bisa menimpa via <Head> Inertia. --}}
        @php($metaTitle = $shareTitle ?? ($brandName ?? config('app.name', 'Junso')))
        @php($metaDesc = $metaDescription ?? config('store.seo.description'))
        <meta name="description" content="{{ $metaDesc }}">
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="{{ $brandName ?? config('app.name', 'Junso') }}">
        <meta property="og:title" content="{{ $metaTitle }}">
        <meta property="og:description" content="{{ $metaDesc }}">
        <meta property="og:url" content="{{ url()->current() }}">
        <meta name="twitter:card" content="{{ ! empty($shareImageUrl) ? 'summary_large_image' : 'summary' }}">
        <meta name="twitter:title" content="{{ $metaTitle }}">
        <meta name="twitter:description" content="{{ $metaDesc }}">
        @if (! empty($shareImageUrl))
            <meta property="og:image" content="{{ $shareImageUrl }}">
            <meta name="twitter:image" content="{{ $shareImageUrl }}">
        @endif

        {{-- Desain Junso selalu terang — latar putih, tanpa dark mode (docs/design-system.md) --}}
        <style>
            html {
                background-color: #ffffff;
            }
        </style>

        @if (! empty($faviconUrl))
            {{-- Favicon yang diunggah admin (Pengaturan → Branding) --}}
            <link rel="icon" href="{{ $faviconUrl }}">
            <link rel="apple-touch-icon" href="{{ $faviconUrl }}">
        @else
            <link rel="icon" href="/favicon.ico" sizes="any">
            <link rel="icon" href="/favicon.svg" type="image/svg+xml">
            <link rel="apple-touch-icon" href="/apple-touch-icon.png">
        @endif

        {{-- Font sans (Inter via Bunny) di-render oleh @fonts dari vite.config.ts;
             font display Alethia Pro dimuat via @font-face di app.css --}}
        @fonts

        @include('partials.analytics')

        {{-- Nama brand untuk judul tab awal (dipakai app.tsx sebelum navigasi SPA) --}}
        <script @if (! empty($cspNonce)) nonce="{{ $cspNonce }}" @endif>window.__BRAND_NAME__ = @json($brandName ?? config('app.name'));</script>

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ $brandName ?? config('app.name', 'Junso') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
