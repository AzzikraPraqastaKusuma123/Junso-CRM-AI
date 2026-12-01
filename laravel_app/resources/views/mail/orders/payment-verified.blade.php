<x-mail.layout>
    <p style="margin:0 0 16px;font-size:16px;">Halo {{ $order->user->name }},</p>
    <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
        Pembayaran untuk pesanan <strong>{{ $order->order_number }}</strong> telah
        <strong>terverifikasi</strong>. Pesanan Anda sedang kami proses dan siapkan
        untuk pengiriman. Kami akan mengabari kembali begitu pesanan dikirim.
    </p>

    <p style="margin:16px 0 8px;font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#6b7280;">Ringkasan</p>
    @include('mail.partials.summary')
</x-mail.layout>
