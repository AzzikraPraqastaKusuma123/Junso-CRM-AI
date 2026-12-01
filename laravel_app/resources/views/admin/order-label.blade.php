{{--
    Label pengiriman siap cetak — dibuka admin di tab baru dari detail pesanan.
    SELF-CONTAINED (tanpa Vite/Inertia) supaya CSS print bersih; ukuran mengikuti
    kertas A6 potret (lazim untuk label), tetap rapi di A4 (label di pojok).
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Label {{ $order->order_number }} ({{ $brandName }})</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        html, body { margin: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
            color: #18181b;
            background: #f4f4f5;
            padding: 24px;
        }
        .label {
            width: 105mm;
            min-height: 148mm;
            margin: 0 auto;
            background: #ffffff;
            border: 1.5px solid #18181b;
            padding: 6mm;
            display: flex;
            flex-direction: column;
            gap: 4mm;
        }
        .row { display: flex; justify-content: space-between; align-items: baseline; gap: 4mm; }
        .brand { font-size: 11px; font-weight: 700; letter-spacing: 0.24em; text-transform: uppercase; color: #09103a; }
        .courier { font-size: 13px; font-weight: 700; text-transform: uppercase; text-align: right; }
        .awb {
            border: 1.5px solid #18181b;
            padding: 3mm;
            text-align: center;
        }
        .awb .caption { font-size: 9px; letter-spacing: 0.18em; text-transform: uppercase; color: #52525b; }
        .awb .number { font-family: 'Courier New', monospace; font-size: 20px; font-weight: 700; letter-spacing: 0.06em; word-break: break-all; }
        .block { border-top: 1px solid #d4d4d8; padding-top: 3mm; }
        .caption { font-size: 9px; letter-spacing: 0.18em; text-transform: uppercase; color: #52525b; margin: 0 0 1.5mm; }
        .name { font-size: 13px; font-weight: 700; margin: 0; }
        .text { font-size: 11px; line-height: 1.5; margin: 0.5mm 0 0; }
        table { width: 100%; border-collapse: collapse; font-size: 10px; }
        th { text-align: left; font-size: 9px; letter-spacing: 0.14em; text-transform: uppercase; color: #52525b; padding: 0 0 1mm; font-weight: 500; }
        th:last-child, td:last-child { text-align: right; }
        td { padding: 0.8mm 0; border-top: 1px solid #e4e4e7; }
        .meta { display: flex; justify-content: space-between; font-size: 10px; color: #52525b; margin-top: auto; padding-top: 3mm; border-top: 1px solid #d4d4d8; }
        .toolbar { max-width: 105mm; margin: 0 auto 16px; display: flex; justify-content: flex-end; }
        .print-btn {
            background: #09103a; color: #fff; border: 0; padding: 10px 24px;
            font-size: 12px; font-weight: 600; letter-spacing: 0.12em; text-transform: uppercase; cursor: pointer;
        }
        .print-btn:hover { background: #111a4f; }
        @media print {
            body { background: #ffffff; padding: 0; }
            .toolbar { display: none; }
            .label { border-width: 1px; margin: 0; }
            @page { size: A6 portrait; margin: 0; }
        }
    </style>
</head>
<body>
    @php
        [$svcCompany, $svcType] = array_pad(explode(':', (string) $order->shipping_service, 2), 2, '');
        $courierLine = strtoupper(trim(($courierCompany ?: $svcCompany).' '.str_replace('_', ' ', $svcType)));
        $totalWeight = $order->items->sum(fn ($item) => max(1, (int) $item->weight_grams) * (int) $item->qty);
    @endphp

    <div class="toolbar">
        <button type="button" class="print-btn" onclick="window.print()">Print Label</button>
    </div>

    <div class="label">
        <div class="row">
            <span class="brand">{{ $brandName }}</span>
            <span class="courier">{{ $courierLine }}</span>
        </div>

        <div class="awb">
            <p class="caption" style="margin:0 0 1mm;">No. Resi (AWB)</p>
            <div class="number">{{ $order->airwaybill_number }}</div>
        </div>

        @if ($routingCode)
            <div class="awb" style="border-style: dashed;">
                <p class="caption" style="margin:0 0 1mm;">Routing Code</p>
                <div class="number">{{ $routingCode }}</div>
            </div>
        @endif

        <div class="block">
            <p class="caption">Penerima</p>
            <p class="name">{{ $order->shipping_recipient_name }}, {{ $order->shipping_phone }}</p>
            <p class="text">
                {{ $order->shipping_address_line }}<br>
                {{ $order->shipping_district }}, {{ $order->shipping_city }},
                {{ $order->shipping_province }} {{ $order->shipping_postal_code }}
            </p>
        </div>

        <div class="block">
            <p class="caption">Pengirim</p>
            <p class="text">
                <strong>{{ $shipperName }}</strong>@if ($shipperPhone), {{ $shipperPhone }}@endif<br>
                @if ($originAddress){{ $originAddress }}@endif
            </p>
        </div>

        <div class="block">
            <p class="caption">Isi Paket</p>
            <table>
                <thead>
                    <tr><th>Produk</th><th>Qty</th></tr>
                </thead>
                <tbody>
                    @foreach ($order->items as $item)
                        <tr>
                            <td>{{ $item->product_name }}@if ($item->variant_name) ({{ $item->variant_name }})@endif</td>
                            <td>{{ $item->qty }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="meta">
            <span>{{ $order->order_number }}</span>
            <span>Berat: {{ number_format($totalWeight / 1000, 2, ',', '.') }} kg</span>
        </div>
    </div>
</body>
</html>
