<x-mail.layout>
    <p style="margin:0 0 16px;font-size:16px;">Halo {{ $order->user->name }},</p>
    <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
        Kabar baik! Pesanan <strong>{{ $order->order_number }}</strong> telah
        <strong>dikirim</strong>. Gunakan nomor resi di bawah untuk melacak.
    </p>

    <div style="background:#f4f4f5;padding:16px;margin:16px 0;">
        <p style="margin:0 0 4px;font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#6b7280;">Nomor Resi</p>
        <p style="margin:0;font-size:18px;font-weight:bold;color:#09103A;">{{ $order->airwaybill_number }}</p>
        @if ($order->shipping_service)
            <p style="margin:8px 0 0;font-size:13px;color:#6b7280;">Layanan: {{ $order->shipping_service }}</p>
        @endif
    </div>

    <p style="margin:16px 0;font-size:14px;line-height:1.6;">
        Anda dapat melacak status pengiriman kapan saja melalui halaman pesanan di akun Anda.
    </p>
</x-mail.layout>
