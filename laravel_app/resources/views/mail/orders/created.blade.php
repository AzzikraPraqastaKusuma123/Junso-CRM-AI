@php
    $rp = fn ($v) => 'Rp ' . number_format((int) $v, 0, ',', '.');
@endphp
<x-mail.layout>
    <p style="margin:0 0 16px;font-size:16px;">Halo {{ $order->user->name }},</p>
    <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
        Terima kasih atas pesanan Anda. Pesanan <strong>{{ $order->order_number }}</strong>
        telah kami terima dan menunggu pembayaran.
    </p>

    <div style="background:#f4f4f5;padding:16px;margin:16px 0;">
        <p style="margin:0 0 8px;font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#6b7280;">Instruksi Pembayaran</p>
        <p style="margin:0;font-size:20px;font-weight:bold;color:#09103A;">{{ $rp($order->total) }}</p>
        @if (count($bankAccounts) > 0)
            <p style="margin:12px 0 4px;font-size:13px;color:#6b7280;">Transfer ke salah satu rekening berikut:</p>
            @foreach ($bankAccounts as $acc)
                <p style="margin:8px 0 0;font-size:14px;line-height:1.6;">
                    <strong>{{ $acc['bank'] }}</strong><br>
                    No. Rekening: <strong>{{ $acc['account_number'] }}</strong><br>
                    Atas Nama: {{ $acc['account_holder'] }}
                </p>
            @endforeach
            <p style="margin:12px 0 0;font-size:14px;">
                Berita Transfer: <strong>{{ $order->order_number }}</strong>
            </p>
        @endif
        @if ($order->payment_deadline_at)
            <p style="margin:12px 0 0;font-size:13px;color:#6b7280;">
                Batas pembayaran: {{ $order->payment_deadline_at->translatedFormat('l, d F Y H:i') }}.
                Pesanan otomatis dibatalkan bila melewati batas.
            </p>
        @endif
    </div>

    <p style="margin:16px 0 8px;font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#6b7280;">Ringkasan</p>
    @include('mail.partials.summary')

    <p style="margin:24px 0 0;font-size:13px;color:#6b7280;line-height:1.6;">
        Setelah membayar, unggah bukti transfer melalui halaman pesanan Anda.
    </p>
</x-mail.layout>
