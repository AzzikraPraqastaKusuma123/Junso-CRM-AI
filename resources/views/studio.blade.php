<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
        <meta name="csrf-token" content="{{ csrf_token() }}" />
        <meta name="theme-color" content="#0B0E14" />
        <title inertia>Studio Editor AI Junso</title>
        <link rel="icon" type="image/svg+xml" href="/icons/studio-editor-icon.svg" />
        <link rel="preconnect" href="https://fonts.bunny.net" />
        <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800,900&display=swap" rel="stylesheet" />
        {{-- Studio Editor AI punya file sendiri: halaman CRM lain tidak ikut memuat mesin video, dan sebaliknya. --}}
        @viteReactRefresh
        @vite(['resources/css/studio.css', 'resources/js/studio.tsx'])
        @inertiaHead
    </head>
    <body class="bg-ink text-white antialiased font-sans">
        @inertia
    </body>
</html>
