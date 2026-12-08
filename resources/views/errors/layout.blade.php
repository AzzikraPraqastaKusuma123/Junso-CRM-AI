<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('code') · Junso CRM</title>
    <link rel="icon" href="/icons/junso-app-icon.svg" type="image/svg+xml">
    <style>
        *{box-sizing:border-box;margin:0}
        body{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;
            font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;
            background:#f5f6f8;color:#101828;-webkit-font-smoothing:antialiased}
        main{width:100%;max-width:420px}
        .brand{display:flex;align-items:center;gap:10px;margin-bottom:32px}
        .brand img{width:32px;height:32px;border-radius:8px}
        .brand span{font-size:13px;font-weight:700;letter-spacing:.16em;color:#09103a}
        .code{font-size:13px;font-weight:600;color:#556070;font-variant-numeric:tabular-nums}
        h1{margin-top:6px;font-size:24px;line-height:1.25;font-weight:600;letter-spacing:-.015em}
        p{margin-top:10px;font-size:14px;line-height:1.6;color:#556070}
        .actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:28px}
        a{display:inline-flex;align-items:center;height:36px;padding:0 14px;border-radius:8px;
            font-size:13px;font-weight:500;text-decoration:none;transition:background .15s}
        .primary{background:#09103a;color:#fff}.primary:hover{background:#1a2563}
        .secondary{border:1px solid #e2e5eb;background:#fff;color:#101828}.secondary:hover{background:#f5f6f8}
    </style>
</head>
<body>
<main>
    <div class="brand"><img src="/icons/junso-app-icon.svg" alt=""><span>JUNSO</span></div>
    <div class="code">Kode @yield('code')</div>
    <h1>@yield('title')</h1>
    <p>@yield('message')</p>
    <div class="actions">
        <a class="primary" href="{{ url('/') }}">Ke beranda</a>
        <a class="secondary" href="javascript:history.back()">Kembali</a>
    </div>
</main>
</body>
</html>
