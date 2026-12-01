<x-mail.layout>
    <p style="margin:0 0 16px;font-size:16px;">Pesanan baru masuk</p>
    <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
        Pesanan <strong>{{ $order->order_number }}</strong> dari
        {{ $order->user->name }} ({{ $order->user->email }}) menunggu pembayaran.
    </p>

    <p style="margin:16px 0 8px;font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#6b7280;">Ringkasan</p>
    @include('mail.partials.summary')

    <p style="margin:24px 0 0;font-size:13px;color:#6b7280;">
        Verifikasi pembayaran melalui panel admin setelah pelanggan mengunggah bukti.
    </p>
</x-mail.layout>
