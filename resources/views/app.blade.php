<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <meta
            name="viewport"
            content="width=device-width, initial-scale=1, viewport-fit=cover"
        />
        <meta name="csrf-token" content="{{ csrf_token() }}" />
        <meta name="theme-color" content="#09103A" />
        @php($isNotApp = request()->is('not-app') || (request()->is('tasks') && request()->query('app') === 'not'))
        <meta name="apple-mobile-web-app-capable" content="yes" />
        <meta name="apple-mobile-web-app-status-bar-style" content="{{ $isNotApp ? 'black-translucent' : 'default' }}" />
        <meta name="apple-mobile-web-app-title" content="{{ $isNotApp ? 'NOT Junso' : 'CRM Junso' }}" />
        <meta name="mobile-web-app-capable" content="yes" />
        <title inertia>CRM Junso</title>
        <link rel="manifest" href="{{ $isNotApp ? '/not-app.webmanifest' : '/manifest.webmanifest' }}" />
        <link rel="icon" type="image/svg+xml" href="/icons/junso-app-icon.svg" />
        <link rel="apple-touch-icon" href="/icons/icon-192.png" />
        <link rel="preconnect" href="https://fonts.bunny.net" />
        <link
            href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800|jetbrains-mono:500,600&display=swap"
            rel="stylesheet"
        />
        <style>
            /* Layar muat Junso: tampil saat aplikasi pertama dibuka dan saat pindah halaman. */
            #junso-loader {
                position: fixed; inset: 0; z-index: 9999;
                display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 14px;
                background: #F4F6FA; transition: opacity .18s ease, visibility .18s ease;
                font-family: Inter, system-ui, sans-serif;
            }
            #junso-loader.is-nav { background: rgba(244, 246, 250, .82); }
            #junso-loader.is-hidden { opacity: 0; visibility: hidden; pointer-events: none; }
            #junso-loader .jl-mark { width: 64px; height: 64px; overflow: visible; }
            #junso-loader .jl-ball { animation: jl-drop 1.1s cubic-bezier(.5, 0, .5, 1) infinite; transform-origin: 256px 300px; }
            #junso-loader .jl-text { font-size: 12px; font-weight: 500; letter-spacing: .01em; color: #526075; }
            #junso-loader .jl-bar { width: 72px; height: 3px; border-radius: 3px; background: #E3E7EF; overflow: hidden; }
            #junso-loader .jl-bar::after { content: ""; display: block; width: 40%; height: 100%; border-radius: 3px; background: #09103A; animation: jl-slide 1.1s ease-in-out infinite; }
            @keyframes jl-drop {
                0% { transform: translateY(-190px); opacity: 0; }
                15% { opacity: 1; }
                55% { transform: translateY(0); }
                68% { transform: translateY(-26px); }
                80%, 100% { transform: translateY(0); }
            }
            @keyframes jl-slide { 0% { transform: translateX(-110%); } 100% { transform: translateX(260%); } }
            @media (prefers-reduced-motion: reduce) {
                #junso-loader .jl-ball, #junso-loader .jl-bar::after { animation: none; }
            }
        </style>
        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx'])
        @inertiaHead
    </head>
    <body class="bg-surface-muted font-sans text-text-primary selection:bg-navy/15 selection:text-navy">
        <div id="junso-loader" role="status" aria-live="polite">
            <svg class="jl-mark" viewBox="110 70 292 380" aria-hidden="true">
                <path d="M320 114 L384 94 V300 A128 128 0 0 1 128 300 H192 A64 64 0 0 0 320 300 Z" fill="#09103A" />
                <circle class="jl-ball" cx="256" cy="300" r="36" fill="#F2B544" />
            </svg>
            <div class="jl-bar"></div>
            <span class="jl-text">Memuat Junso…</span>
        </div>
        @inertia
        <script>
            // Sembunyikan layar muat awal setelah halaman pertama tampil tanpa memicu reflow dini.
            (function () {
                var init = function () {
                    var loader = document.getElementById('junso-loader');
                    if (!loader) return;
                    var hide = function () {
                        loader.classList.add('is-hidden');
                        loader.classList.add('is-nav');
                    };
                    var root = document.getElementById('app');
                    if (!root || !window.MutationObserver) { window.addEventListener('load', hide); return; }
                    if (root.childElementCount > 0) {
                        setTimeout(hide, 120);
                        return;
                    }
                    var failsafe = setTimeout(hide, 10000);
                    var obs = new MutationObserver(function () {
                        if (root.childElementCount > 0) { obs.disconnect(); clearTimeout(failsafe); setTimeout(hide, 150); }
                    });
                    obs.observe(root, { childList: true });
                };
                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', init, { once: true });
                } else {
                    init();
                }
            })();
        </script>
    </body>
</html>
