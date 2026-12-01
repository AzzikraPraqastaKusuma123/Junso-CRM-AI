<x-mail.layout>
    <p style="margin:0 0 16px;font-size:16px;">Halo {{ $membership->user->name }},</p>
    <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
        Selamat! Keanggotaan <strong>Junso Skin Club</strong> Anda telah
        <strong>aktif</strong>. Tunjukkan kartu keanggotaan digital Anda untuk
        menikmati benefit member.
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:8px 0 16px;background:#09103A;border-radius:8px;">
        <tr>
            <td style="padding:20px 24px;color:#ffffff;">
                <p style="margin:0 0 4px;font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#9aa3c7;">Nomor Member</p>
                <p style="margin:0 0 12px;font-size:20px;letter-spacing:3px;font-weight:bold;">{{ trim(chunk_split($membership->member_no, 4, ' ')) }}</p>
                <p style="margin:0;font-size:12px;color:#cbd2ec;">
                    Tipe {{ $membership->tier }} ·
                    Berlaku s/d {{ $membership->expires_at?->translatedFormat('d F Y') }}
                </p>
            </td>
        </tr>
    </table>

    <p style="margin:16px 0 0;font-size:14px;line-height:1.6;">
        Buka halaman <strong>Akun &rarr; Skin Club</strong> untuk melihat kartu Anda.
        Saat checkout, masukkan nomor member untuk mendapat potongan harga member.
    </p>
</x-mail.layout>
