<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title ?? config('store.name') }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#1a1a1a;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:24px 0;">
        <tr>
            <td align="center">
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;">
                    {{-- Header navy --}}
                    <tr>
                        <td style="background:#09103A;padding:24px 32px;">
                            <span style="color:#ffffff;font-size:22px;font-weight:bold;letter-spacing:2px;text-transform:uppercase;">{{ config('store.name') }}</span>
                        </td>
                    </tr>
                    {{-- Konten --}}
                    <tr>
                        <td style="padding:32px;">
                            {{ $slot }}
                        </td>
                    </tr>
                    {{-- Footer --}}
                    <tr>
                        <td style="padding:24px 32px;background:#f4f4f5;color:#6b7280;font-size:12px;line-height:1.6;">
                            Email ini dikirim otomatis oleh {{ config('store.name') }}.<br>
                            Butuh bantuan? Hubungi kami di {{ config('store.contact_email') }}.<br>
                            &copy; {{ date('Y') }} {{ config('store.name') }} (PT Prima Indah Esthera).
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
