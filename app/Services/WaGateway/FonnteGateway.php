<?php

namespace App\Services\WaGateway;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Adaptor gerbang Fonnte. Grup dikenali lewat ID berakhiran @g.us.
 * Field webhook bisa berbeda antar versi Fonnte, jadi dibaca defensif.
 */
class FonnteGateway implements WaGatewayInterface
{
    public function __construct(
        private readonly string $token,
    ) {}

    public function provider(): string
    {
        return 'fonnte';
    }

    public function sendGroupMessage(string $groupJid, string $text): array
    {
        if ($this->token === '') {
            return ['ok' => false, 'message' => 'Token Fonnte belum diisi.'];
        }

        try {
            $res = Http::timeout(15)
                ->withHeaders(['Authorization' => $this->token])
                ->asForm()
                ->post('https://api.fonnte.com/send', [
                    'target' => $groupJid,
                    'message' => $text,
                ]);

            $ok = $res->successful() && (bool) ($res->json('status') ?? false);

            return [
                'ok' => $ok,
                'message' => $ok ? 'Terkirim ke grup.' : (string) ($res->json('reason') ?? 'Gagal mengirim via Fonnte.'),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Fonnte tidak terjangkau: '.$e->getMessage()];
        }
    }

    public function sendPrivateMessage(string $phone, string $text): array
    {
        $result = $this->sendGroupMessage(preg_replace('/\D+/', '', $phone) ?? '', $text);

        return $result['ok'] ? ['ok' => true, 'message' => 'Terkirim lewat chat pribadi.'] : $result;
    }

    public function parseInbound(array $payload): ?array
    {
        // Fonnte mengirim nama grup di "group" saat pesan berasal dari grup.
        $groupName = trim((string) ($payload['group'] ?? ''));
        $isGroup = $groupName !== '' || str_contains((string) ($payload['sender'] ?? ''), '@g.us');
        if (! $isGroup) {
            return null;
        }

        // Untuk grup, "sender" umumnya ID grup, "member" nomor pengirim aslinya.
        $groupJid = trim((string) ($payload['sender'] ?? ''));
        $senderPhone = trim((string) ($payload['member'] ?? $payload['pengirim'] ?? ''));
        $media = WaMedia::fromFonnte($payload);
        $body = WaMedia::body($media, trim((string) ($payload['message'] ?? '')));
        if ($groupJid === '' || $body === '') {
            return null;
        }

        return [
            'media_type' => $media,
            'group_jid' => $groupJid,
            'group_name' => $groupName !== '' ? $groupName : $groupJid,
            'sender_name' => trim((string) ($payload['name'] ?? '')) ?: 'Anggota',
            'sender_phone' => $senderPhone,
            'body' => $body,
            'mentioned_bot' => isset($payload['mentioned']) ? (bool) $payload['mentioned'] : false,
            'message_id' => trim((string) ($payload['inboxid'] ?? $payload['id'] ?? $payload['message_id'] ?? '')),
            // Pesan dari nomor bot sendiri, misalnya Admin mengetik langsung dari HP bot.
            'from_me' => filter_var($payload['fromMe'] ?? $payload['from_me'] ?? false, FILTER_VALIDATE_BOOL)
                || ($senderPhone !== '' && preg_replace('/\D+/', '', $senderPhone) === preg_replace('/\D+/', '', (string) ($payload['device'] ?? ''))),
        ];
    }

    public function parsePrivate(array $payload): ?array
    {
        $sender = trim((string) ($payload['sender'] ?? ''));
        $body = trim((string) ($payload['message'] ?? ''));
        if ($sender === '' || $body === '' || trim((string) ($payload['group'] ?? '')) !== '' || str_contains($sender, '@g.us')) {
            return null;
        }

        return [
            'sender_phone' => $sender,
            'sender_name' => trim((string) ($payload['name'] ?? '')),
            'body' => $body,
            'message_id' => trim((string) ($payload['inboxid'] ?? $payload['id'] ?? $payload['message_id'] ?? '')),
            'from_me' => filter_var($payload['fromMe'] ?? $payload['from_me'] ?? false, FILTER_VALIDATE_BOOL),
        ];
    }
}
