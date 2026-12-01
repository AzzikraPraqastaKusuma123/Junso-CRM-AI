<x-mail.layout :title="'Atur Ulang Password'">
    <p style="margin:0 0 16px;font-size:16px;">Halo{{ $name ? ' '.$name : '' }},</p>
    <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
        Kami menerima permintaan untuk mengatur ulang password akun Anda di
        {{ config('store.name') }}. Klik tombol di bawah untuk membuat password baru.
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" style="margin:24px 0;">
        <tr>
            <td style="background:#09103A;">
                <a href="{{ $url }}" style="display:inline-block;padding:14px 28px;color:#ffffff;font-size:13px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;text-decoration:none;">
                    Atur Ulang Password
                </a>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
        Tautan ini berlaku selama {{ $expireMinutes }} menit. Jika Anda tidak meminta
        perubahan ini, abaikan email ini. Password Anda tetap aman.
    </p>

    <p style="margin:16px 0 0;font-size:12px;line-height:1.6;color:#6b7280;word-break:break-all;">
        Jika tombol tidak berfungsi, salin dan tempel tautan berikut ke browser Anda:<br>
        <a href="{{ $url }}" style="color:#09103A;">{{ $url }}</a>
    </p>
</x-mail.layout>
