<x-mail.layout>
    <p style="margin:0 0 16px;font-size:16px;">Halo {{ $order->user->name }},</p>
    <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
        Mohon maaf, bukti pembayaran untuk pesanan <strong>{{ $order->order_number }}</strong>
        belum dapat kami terima.
    </p>

    @if ($reason)
        <div style="background:#fef2f2;border-left:4px solid #dc2626;padding:12px 16px;margin:16px 0;">
            <p style="margin:0;font-size:14px;color:#991b1b;">Alasan: {{ $reason }}</p>
        </div>
    @endif

    <p style="margin:16px 0;font-size:14px;line-height:1.6;">
        Silakan periksa kembali dan unggah ulang bukti pembayaran yang benar melalui
        halaman pesanan Anda. Batas waktu pembayaran telah kami perpanjang.
    </p>
</x-mail.layout>
