<?php

namespace App\Services\WaGateway;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Adaptor gerbang Wablas. Pengiriman grup lewat endpoint /api/v2/group/text,
 * domain server diisi di Setelan (mis. https://solo.wablas.com).
 */
class WablasGateway implements WaGatewayInterface
{
    public function __construct(
        private readonly string $token,
        private readonly string $baseUrl,
    ) {}

    public function provider(): string
    {
        return 'wablas';
    }

    private function base(): string
    {
        $base = rtrim($this->baseUrl, '/');

        return $base !== '' ? $base : 'https://wablas.com';
    }

    public function sendGroupMessage(string $groupJid, string $text): array
    {
        if ($this->token === '') {
            return ['ok' => false, 'message' => 'Token Wablas belum diisi.'];
        }

        try {
            $res = Http::timeout(15)
                ->withHeaders(['Authorization' => $this->token])
                ->post($this->base().'/api/v2/group/text', [
                    'data' => [
                        ['phone' => $groupJid, 'message' => $text],
                    ],
                ]);

            $ok = $res->successful() && (bool) ($res->json('status') ?? false);

            return [
                'ok' => $ok,
                'message' => $ok ? 'Terkirim ke grup.' : (string) ($res->json('message') ?? 'Gagal mengirim via Wablas.'),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Wablas tidak terjangkau: '.$e->getMessage()];
        }
    }

    public function sendPrivateMessage(string $phone, string $text): array
    {
        if ($this->token === '') {
            return ['ok' => false, 'message' => 'Token Wablas belum diisi.'];
        }

        try {
            $res = Http::timeout(15)
                ->withHeaders(['Authorization' => $this->token])
                ->post($this->base().'/api/v2/send-message', [
                    'data' => [
                        ['phone' => preg_replace('/\D+/', '', $phone), 'message' => $text],
                    ],
                ]);

            $ok = $res->successful() && (bool) ($res->json('status') ?? false);

            return [
                'ok' => $ok,
                'message' => $ok ? 'Terkirim lewat chat pribadi.' : (string) ($res->json('message') ?? 'Gagal mengirim via Wablas.'),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Wablas tidak terjangkau: '.$e->getMessage()];
        }
    }

    public function parseInbound(array $payload): ?array
    {
        $isGroup = filter_var($payload['isGroup'] ?? false, FILTER_VALIDATE_BOOL)
            || str_contains((string) ($payload['phone'] ?? ''), '@g.us');
        if (! $isGroup) {
            return null;
        }

        $groupJid = trim((string) ($payload['phone'] ?? $payload['group'] ?? ''));
        $media = WaMedia::fromWablas($payload);
        $body = WaMedia::body($media, trim((string) ($payload['message'] ?? '')));
        if ($groupJid === '' || $body === '') {
            return null;
        }

        return [
            'media_type' => $media,
            'group_jid' => $groupJid,
            'group_name' => trim((string) ($payload['groupName'] ?? $payload['group'] ?? '')) ?: $groupJid,
            'sender_name' => trim((string) ($payload['pushName'] ?? $payload['name'] ?? '')) ?: 'Anggota',
            'sender_phone' => trim((string) ($payload['sender'] ?? '')),
            'body' => $body,
            'mentioned_bot' => isset($payload['mentioned']) ? (bool) $payload['mentioned'] : false,
            'message_id' => trim((string) ($payload['id'] ?? $payload['message_id'] ?? '')),
            'from_me' => filter_var($payload['isFromMe'] ?? $payload['fromMe'] ?? false, FILTER_VALIDATE_BOOL),
        ];
    }

    public function parsePrivate(array $payload): ?array
    {
        $phone = trim((string) ($payload['phone'] ?? ''));
        $body = trim((string) ($payload['message'] ?? ''));
        if ($phone === '' || $body === '' || filter_var($payload['isGroup'] ?? false, FILTER_VALIDATE_BOOL) || str_contains($phone, '@g.us')) {
            return null;
        }

        return [
            'sender_phone' => $phone,
            'sender_name' => trim((string) ($payload['pushName'] ?? $payload['name'] ?? '')),
            'body' => $body,
            'message_id' => trim((string) ($payload['id'] ?? $payload['message_id'] ?? '')),
            'from_me' => filter_var($payload['isFromMe'] ?? $payload['fromMe'] ?? false, FILTER_VALIDATE_BOOL),
        ];
    }
}
