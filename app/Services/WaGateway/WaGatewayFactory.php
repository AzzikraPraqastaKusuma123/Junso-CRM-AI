<?php

namespace App\Services\WaGateway;

use App\Services\CrmSettingsService;

class WaGatewayFactory
{
    public function __construct(
        private readonly CrmSettingsService $settings,
    ) {}

    /** Gerbang aktif sesuai pilihan Admin, atau null bila belum dikonfigurasi. */
    public function make(): ?WaGatewayInterface
    {
        $token = trim((string) $this->settings->get('wa_group_token'));
        if ($token === '') {
            return null;
        }

        $provider = strtolower(trim((string) $this->settings->get('wa_group_provider'))) ?: 'fonnte';

        return match ($provider) {
            'wablas' => new WablasGateway($token, trim((string) $this->settings->get('wa_group_base_url'))),
            default => new FonnteGateway($token),
        };
    }

    public function activeProvider(): string
    {
        return strtolower(trim((string) $this->settings->get('wa_group_provider'))) ?: 'fonnte';
    }

    /**
     * Baca payload webhook memakai adaptor provider aktif. Token tidak diperlukan
     * untuk membaca pesan masuk, jadi tetap bisa walau belum dikonfigurasi penuh.
     *
     * @param  array<string, mixed>  $payload
     * @return array{group_jid: string, group_name: string, sender_name: string, sender_phone: string, body: string, mentioned_bot: bool, message_id: string, from_me: bool, media_type: string|null}|null
     */
    public function parse(array $payload): ?array
    {
        $parser = match ($this->activeProvider()) {
            'wablas' => new WablasGateway('', trim((string) $this->settings->get('wa_group_base_url'))),
            default => new FonnteGateway(''),
        };

        return $parser->parseInbound($payload);
    }

    /**
     * Baca chat pribadi ke nomor bot memakai adaptor provider aktif.
     *
     * @param  array<string, mixed>  $payload
     * @return array{sender_phone: string, sender_name: string, body: string, message_id: string, from_me: bool}|null
     */
    public function parsePrivate(array $payload): ?array
    {
        $parser = match ($this->activeProvider()) {
            'wablas' => new WablasGateway('', trim((string) $this->settings->get('wa_group_base_url'))),
            default => new FonnteGateway(''),
        };

        return $parser->parsePrivate($payload);
    }
}
