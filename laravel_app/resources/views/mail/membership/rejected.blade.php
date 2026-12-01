<x-mail.layout>
    <p style="margin:0 0 16px;font-size:16px;">Halo {{ $membership->user->name }},</p>
    <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
        Mohon maaf, pendaftaran <strong>Junso Skin Club</strong> Anda belum dapat
        kami aktifkan.
    </p>

    @if ($reason)
        <p style="margin:0 0 8px;font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#6b7280;">Alasan</p>
        <p style="margin:0 0 16px;padding:12px 16px;background:#fef2f2;border:1px solid #fecaca;border-radius:6px;font-size:14px;color:#b91c1c;">
            {{ $reason }}
        </p>
    @endif

    <p style="margin:16px 0 0;font-size:14px;line-height:1.6;">
        Anda dapat mendaftar ulang dari halaman <strong>Akun &rarr; Skin Club</strong>.
        Bila ada pertanyaan, silakan hubungi kami di {{ config('store.contact_email') }}.
    </p>
</x-mail.layout>
