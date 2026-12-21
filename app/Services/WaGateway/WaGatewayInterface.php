<?php

namespace App\Services\WaGateway;

/**
 * Jembatan ke gerbang WhatsApp tidak resmi (Fonnte / Wablas) untuk grup.
 */
interface WaGatewayInterface
{
    public function provider(): string;

    /**
     * Kirim pesan teks ke sebuah grup.
     *
     * @return array{ok: bool, message: string}
     */
    public function sendGroupMessage(string $groupJid, string $text): array;

    /**
     * Kirim pesan pribadi ke satu nomor, misalnya jawaban #cekpesanan.
     *
     * @return array{ok: bool, message: string}
     */
    public function sendPrivateMessage(string $phone, string $text): array;

    /**
     * Baca payload webhook masuk menjadi bentuk baku, atau null bila bukan pesan grup yang relevan.
     *
     * @param  array<string, mixed>  $payload
     * @return array{group_jid: string, group_name: string, sender_name: string, sender_phone: string, body: string, mentioned_bot: bool, message_id: string, from_me: bool}|null
     */
    public function parseInbound(array $payload): ?array;
}
