{{--
    Layout halaman error ber-branding Junso. Sengaja SELF-CONTAINED (CSS inline,
    tanpa Vite/Inertia/DB) agar tetap tampil rapi meski terjadi error server (500)
    atau aset/koneksi bermasalah. Warna & gaya mengikuti design-system: navy
    #09103a, latar putih, sudut tajam (radius 0), judul serif Alethia Pro
    (font klien, diambil dari build Vite bila tersedia; fallback Georgia).
--}}
@php
    try {
        $alethiaUrl = \Illuminate\Support\Facades\Vite::asset('resources/fonts/alethiapro-regular.woff2');
    } catch (\Throwable) {
        $alethiaUrl = null; // manifest/build bermasalah — judul jatuh ke Georgia
    }
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') ({{ config('app.name', 'Junso') }})</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link href="https://fonts.bunny.net/css?family=inter:400,500" rel="stylesheet">
    <style>
        @if ($alethiaUrl)
        @font-face {
            font-family: 'Alethia Pro';
            src: url('{{ $alethiaUrl }}') format('woff2');
            font-weight: 400;
            font-style: normal;
            font-display: swap;
        }
        @endif
        *, *::before, *::after { box-sizing: border-box; }
        html, body { margin: 0; height: 100%; }
        body {
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100%;
            padding: 24px;
            background: #ffffff;
            color: #18181b;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .wrap { width: 100%; max-width: 32rem; text-align: center; }
        .brand {
            margin: 0 0 2rem;
            font-size: 0.75rem;
            font-weight: 500;
            letter-spacing: 0.32em;
            text-transform: uppercase;
            color: #09103a;
        }
        .code {
            margin: 0;
            font-family: 'Alethia Pro', Georgia, serif;
            font-size: 5.5rem;
            line-height: 1;
            font-weight: 400;
            color: #09103a;
        }
        .title {
            margin: 0.75rem 0 0;
            font-family: 'Alethia Pro', Georgia, serif;
            font-size: 1.875rem;
            font-weight: 400;
            color: #09103a;
        }
        .msg {
            margin: 1rem auto 2rem;
            max-width: 26rem;
            font-size: 0.95rem;
            line-height: 1.6;
            color: #52525b;
        }
        .btn {
            display: inline-block;
            padding: 0.85rem 2rem;
            background: #09103a;
            color: #ffffff;
            font-size: 0.8rem;
            font-weight: 500;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            text-decoration: none;
            transition: background 0.15s ease;
        }
        .btn:hover { background: #111a4f; }
    </style>
</head>
<body>
    <main class="wrap">
        <p class="brand">{{ config('app.name', 'Junso') }}</p>
        <p class="code">@yield('code')</p>
        <h1 class="title">@yield('title')</h1>
        <p class="msg">@yield('message')</p>
        <a class="btn" href="/">Kembali ke Beranda</a>
    </main>
</body>
</html>
