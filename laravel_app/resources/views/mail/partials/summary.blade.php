@php
    $rp = fn ($v) => 'Rp ' . number_format((int) $v, 0, ',', '.');
@endphp
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-top:8px;">
    @foreach ($order->items as $item)
        <tr>
            <td style="padding:8px 0;border-bottom:1px solid #eee;font-size:14px;">
                {{ $item->product_name }}
                <span style="color:#6b7280;"> &times; {{ $item->qty }}</span>
            </td>
            <td style="padding:8px 0;border-bottom:1px solid #eee;font-size:14px;text-align:right;">{{ $rp($item->line_total) }}</td>
        </tr>
    @endforeach
    <tr>
        <td style="padding:8px 0;font-size:14px;color:#6b7280;">Subtotal</td>
        <td style="padding:8px 0;font-size:14px;text-align:right;">{{ $rp($order->subtotal) }}</td>
    </tr>
    @if ($order->member_discount > 0)
        <tr>
            <td style="padding:4px 0;font-size:14px;color:#6b7280;">Diskon Member</td>
            <td style="padding:4px 0;font-size:14px;text-align:right;">&minus; {{ $rp($order->member_discount) }}</td>
        </tr>
    @endif
    @if ($order->voucher_discount > 0)
        <tr>
            <td style="padding:4px 0;font-size:14px;color:#6b7280;">Voucher {{ $order->voucher_code }}</td>
            <td style="padding:4px 0;font-size:14px;text-align:right;">&minus; {{ $rp($order->voucher_discount) }}</td>
        </tr>
    @endif
    <tr>
        <td style="padding:4px 0;font-size:14px;color:#6b7280;">Ongkos Kirim</td>
        <td style="padding:4px 0;font-size:14px;text-align:right;">{{ $order->is_first_order_free_shipping ? 'Gratis' : $rp($order->shipping_cost) }}</td>
    </tr>
    <tr>
        <td style="padding:12px 0 0;font-size:16px;font-weight:bold;color:#09103A;">Total</td>
        <td style="padding:12px 0 0;font-size:16px;font-weight:bold;text-align:right;color:#09103A;">{{ $rp($order->total) }}</td>
    </tr>
</table>
