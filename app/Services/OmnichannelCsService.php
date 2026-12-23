<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\WaGateway\WaGatewayFactory;

/**
 * Layanan Inbox Chat Pembeli Omnichannel (CS Terpadu):
 * - TikTok Shop Buyer Customer Service Chat
 * - Shopee Buyer Chat
 * - WhatsApp 1-on-1 Follow-up Pesanan (belum bayar, resi kirim, repeat order)
 * - Bantu Tulis AI untuk balasan CS
 */
class OmnichannelCsService
{
    public function __construct(
        private readonly TikTokShopAdapter $tiktok,
        private readonly ShopeeAdapter $shopee,
        private readonly WaGatewayFactory $waFactory,
        private readonly AiInsightService $ai,
        private readonly ActivityService $activity,
    ) {}

    /** @return array<string, mixed> */
    public function listTikTokConversations(): array
    {
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->where('is_active', true)->first();
        if ($channel === null) {
            return ['ok' => false, 'message' => 'Akun TikTok Shop belum aktif.', 'conversations' => []];
        }

        return $this->tiktok->fetchBuyerCsConversations($channel);
    }

    /** @return array<string, mixed> */
    public function listTikTokMessages(string $conversationId): array
    {
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->where('is_active', true)->first();
        if ($channel === null) {
            return ['ok' => false, 'message' => 'Akun TikTok Shop belum aktif.', 'messages' => []];
        }

        return $this->tiktok->fetchBuyerCsMessages($channel, $conversationId);
    }

    /** @return array<string, mixed> */
    public function sendTikTokReply(string $conversationId, string $content, ?User $actor): array
    {
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->where('is_active', true)->first();
        if ($channel === null) {
            return ['ok' => false, 'message_id' => null, 'message' => 'Akun TikTok Shop belum aktif.'];
        }

        $res = $this->tiktok->sendBuyerCsMessage($channel, $conversationId, $content);
        if ($res['ok'] && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Inbox CS Pembeli',
                message: "Membalas chat pembeli TikTok Shop (#{$conversationId})",
                publicMessage: 'Membalas chat pembeli TikTok Shop',
                link: '/web-chat?channel=tiktok',
                action: 'cs.tiktok.reply',
            );
        }

        return $res;
    }

    /** @return array<string, mixed> */
    public function listShopeeConversations(): array
    {
        $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->where('is_active', true)->first();
        if ($channel === null) {
            return ['ok' => false, 'message' => 'Akun Shopee belum aktif.', 'conversations' => []];
        }

        return $this->shopee->fetchBuyerConversations($channel);
    }

    /** @return array<string, mixed> */
    public function listShopeeMessages(string $conversationId): array
    {
        $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->where('is_active', true)->first();
        if ($channel === null) {
            return ['ok' => false, 'message' => 'Akun Shopee belum aktif.', 'messages' => []];
        }

        return $this->shopee->fetchBuyerMessages($channel, $conversationId);
    }

    /** @return array<string, mixed> */
    public function sendShopeeReply(string $toId, string $content, ?User $actor): array
    {
        $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->where('is_active', true)->first();
        if ($channel === null) {
            return ['ok' => false, 'message_id' => null, 'message' => 'Akun Shopee belum aktif.'];
        }

        $res = $this->shopee->sendBuyerMessage($channel, $toId, $content);
        if ($res['ok'] && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Inbox CS Pembeli',
                message: "Membalas chat pembeli Shopee (ID {$toId})",
                publicMessage: 'Membalas chat pembeli Shopee',
                link: '/web-chat?channel=shopee',
                action: 'cs.shopee.reply',
            );
        }

        return $res;
    }

    /**
     * Daftar antrean follow-up WhatsApp 1-on-1 untuk pesanan belum dibayar, sudah dikirim (kirim resi), dan selesai.
     *
     * @return array<string, mixed>
     */
    public function listWaFollowupQueue(string $type = 'unpaid'): array
    {
        $gateway = $this->waFactory->make();
        $q = OmnichannelOrder::query()
            ->with(['channel:id,code,name', 'customer:id,name,phone_normalized'])
            ->where(function ($sub): void {
                $sub->whereNotNull('buyer_phone')->where('buyer_phone', '!=', '')
                    ->orWhereHas('customer', fn ($c) => $c->whereNotNull('phone_normalized')->where('phone_normalized', '!=', ''));
            })
            ->latest('ordered_at')
            ->limit(40);

        if ($type === 'unpaid') {
            $q->where('status_unified', UnifiedOrderStatus::Unpaid);
        } elseif ($type === 'shipped') {
            $q->where('status_unified', UnifiedOrderStatus::Shipped);
        } elseif ($type === 'completed') {
            $q->where('status_unified', UnifiedOrderStatus::Completed);
        }

        $items = $q->get()->map(static function (OmnichannelOrder $o): array {
            $phone = trim((string) ($o->buyer_phone ?: $o->customer?->phone_normalized ?: ''));
            $buyer = $o->buyer_name ?: ($o->customer?->name ?: 'Kak');
            $suggested = match ($o->status_unified) {
                UnifiedOrderStatus::Unpaid => "Halo Kak {$buyer}, pesanan JUNSO #{$o->order_number} masih menunggu pembayaran. Jika ada kendala pembayaran atau pertanyaan produk, silakan balas pesan ini ya.",
                UnifiedOrderStatus::Shipped => "Halo Kak {$buyer}, pesanan JUNSO #{$o->order_number} sudah dikirim".($o->airwaybill_number ? " dengan nomor resi {$o->airwaybill_number}" : '').'. Terima kasih sudah berbelanja di JUNSO.',
                default => "Halo Kak {$buyer}, terima kasih sudah memakai produk JUNSO (pesanan #{$o->order_number}). Jangan lupa klaim poin dan voucher repeat order di website junso.id ya.",
            };

            return [
                'order_id' => $o->id,
                'order_number' => $o->order_number,
                'channel_name' => $o->channel?->name ?? 'Toko',
                'status' => $o->status_unified->value,
                'buyer_name' => $buyer,
                'phone' => $phone,
                'airwaybill_number' => $o->airwaybill_number,
                'ordered_at' => $o->ordered_at?->toIso8601String(),
                'suggested_message' => $suggested,
            ];
        })->values()->all();

        return [
            'ok' => true,
            'gateway_ready' => $gateway !== null,
            'provider' => $this->waFactory->activeProvider(),
            'items' => $items,
        ];
    }

    /** @return array{ok: bool, message: string} */
    public function sendWaPrivateFollowup(string $phone, string $text, ?User $actor): array
    {
        $gateway = $this->waFactory->make();
        if ($gateway === null) {
            return ['ok' => false, 'message' => 'Token gerbang WhatsApp (Fonnte/Wablas) belum diisi di Setelan API.'];
        }

        $res = $gateway->sendPrivateMessage(trim($phone), trim($text));
        if ($res['ok'] && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Inbox CS Pembeli',
                message: 'Mengirim follow-up WhatsApp 1-on-1 ke pembeli',
                publicMessage: 'Mengirim follow-up WhatsApp 1-on-1 ke pembeli',
                link: '/web-chat?channel=whatsapp',
                action: 'cs.whatsapp.followup',
            );
        }

        return $res;
    }

    /** @return array{ok: bool, reply: string, provider: string} */
    public function draftAiCsReply(string $channelLabel, string $buyerName, string $lastMessage): array
    {
        $cleanBuyer = trim($buyerName) !== '' ? trim($buyerName) : 'Kak';
        $prompt = implode("\n", [
            "Kamu adalah Customer Service resmi brand skincare pria JUNSO di kanal {$channelLabel}.",
            'Tulis 1 balasan singkat (maksimal 3 kalimat), ramah, sopan, solutif, dalam Bahasa Indonesia tanpa emoji berlebihan.',
            'Nama pembeli: '.$cleanBuyer,
            $lastMessage !== '' ? 'Pesan terakhir pembeli: '.$lastMessage : 'Sapa pembeli dengan ramah dan tawarkan bantuan produk/pesanan.',
            'Balas JSON murni: {"reply": "isi balasan"}',
        ]);

        $res = $this->ai->promptJson($prompt, 'cs.omnichannel_reply');
        if (is_array($res) && is_string($res['reply'] ?? null) && trim($res['reply']) !== '') {
            return ['ok' => true, 'provider' => 'gemini', 'reply' => trim((string) $res['reply'])];
        }

        return [
            'ok' => true,
            'provider' => 'local',
            'reply' => "Halo Kak {$cleanBuyer}, terima kasih sudah menghubungi JUNSO Official. Mohon informasikan nomor pesanan atau detail produk yang ingin ditanyakan agar tim kami bisa segera membantu.",
        ];
    }
}
