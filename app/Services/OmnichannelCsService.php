<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\KnowledgeEntry;
use App\Models\OmnichannelOrder;
use App\Models\QcComplaint;
use App\Models\User;
use App\Services\Assistant\JunsoMarketingBrain;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\WaGateway\WaGatewayFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Layanan Inbox Chat Pembeli Omnichannel (CS Terpadu):
 * - TikTok Shop Buyer Customer Service Chat (paginasi, foto, kartu produk/pesanan/resi/retur, SLA, konteks pesanan CRM)
 * - Shopee Buyer Chat
 * - WhatsApp 1-on-1 Follow-up Pesanan (belum bayar, resi kirim, repeat order)
 * - Bantu Tulis AI CS sadar pesanan dan patuh PerBPOM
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
    public function listTikTokConversations(
        ?string $search = null,
        string $filter = 'all',
        ?string $pageToken = null,
        bool $canViewFinancials = false,
    ): array {
        $channel = $this->activeTikTokChannel();
        if ($channel === null) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'cs_scope_granted' => false,
                'shop_name' => null,
                'message' => 'Akun TikTok Shop belum aktif.',
                'conversations' => [],
                'total_count' => 0,
                'unread_total' => 0,
                'has_more' => false,
                'next_page_token' => null,
                'catalog_products' => [],
                'recent_orders' => [],
            ];
        }

        $grantedScopes = array_map(
            static fn ($s): string => strtolower(trim((string) $s)),
            (array) ($channel->credentials['granted_scopes'] ?? []),
        );
        $csScopeGranted = false;
        foreach ($grantedScopes as $sc) {
            if (str_contains($sc, 'customer_service')) {
                $csScopeGranted = true;
                break;
            }
        }

        $res = $this->tiktok->fetchBuyerCsConversations($channel, 20, $pageToken, 5);
        $conversations = (array) ($res['conversations'] ?? []);

        // Enrich dengan jumlah pesanan TikTok pembeli di CRM (cocok berdasarkan nama / buyer_user_id).
        $recentOrders = $this->recentTikTokOrders($channel, $canViewFinancials);
        $ordersByBuyerKey = [];
        foreach ($recentOrders as $ord) {
            $nameKey = mb_strtolower(trim((string) ($ord['buyer_name'] ?? '')));
            if ($nameKey !== '') {
                $ordersByBuyerKey[$nameKey][] = $ord;
            }
            $uidKey = trim((string) ($ord['buyer_user_id'] ?? ''));
            if ($uidKey !== '') {
                $ordersByBuyerKey['uid:'.$uidKey][] = $ord;
            }
        }

        $unreadTotal = 0;
        foreach ($conversations as &$conv) {
            $unreadTotal += (int) ($conv['unread_count'] ?? 0);
            $uid = trim((string) ($conv['buyer_id'] ?? ''));
            $nameKey = mb_strtolower(trim((string) ($conv['buyer_name'] ?? '')));
            $matched = ($uid !== '' && isset($ordersByBuyerKey['uid:'.$uid]))
                ? $ordersByBuyerKey['uid:'.$uid]
                : ($ordersByBuyerKey[$nameKey] ?? []);

            $conv['matched_orders_count'] = count($matched);
            $conv['latest_order_number'] = $matched[0]['order_number'] ?? null;
            $conv['latest_order_status'] = $matched[0]['status_label'] ?? null;
        }
        unset($conv);

        $filterNorm = strtolower(trim($filter));
        if ($filterNorm === 'unread') {
            $conversations = array_values(array_filter(
                $conversations,
                static fn (array $c): bool => (int) ($c['unread_count'] ?? 0) > 0,
            ));
        }

        $kw = mb_strtolower(trim((string) ($search ?? '')));
        if ($kw !== '') {
            $conversations = array_values(array_filter($conversations, static function (array $c) use ($kw): bool {
                $hay = mb_strtolower(
                    ($c['buyer_name'] ?? '').' '.
                    ($c['last_message'] ?? '').' '.
                    ($c['latest_order_number'] ?? '')
                );

                return str_contains($hay, $kw);
            }));
        }

        return [
            ...$res,
            'cs_scope_granted' => $csScopeGranted || ($res['ok'] && ! ($res['scope_missing'] ?? false)),
            'shop_name' => $channel->shop_name ?: $channel->name,
            'conversations' => array_values($conversations),
            'total_count' => count($conversations),
            'unread_total' => $unreadTotal,
            'catalog_products' => $this->tiktokCatalogProducts($channel),
            'recent_orders' => array_slice($recentOrders, 0, 20),
        ];
    }

    /** @return array<string, mixed> */
    public function listTikTokMessages(
        string $conversationId,
        ?string $pageToken = null,
        ?string $buyerName = null,
        ?string $buyerId = null,
        bool $canViewFinancials = false,
    ): array {
        $channel = $this->activeTikTokChannel();
        if ($channel === null) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'Akun TikTok Shop belum aktif.',
                'messages' => [],
                'has_more' => false,
                'next_page_token' => null,
                'buyer_context' => ['orders' => [], 'complaints' => []],
            ];
        }

        $res = $this->tiktok->fetchBuyerCsMessages($channel, $conversationId, 20, $pageToken);

        if (($res['ok'] ?? false) && ! empty($res['messages'])) {
            $skuMap = $this->tiktokListingSkuMap($channel);
            $res['messages'] = array_map(static function (array $m) use ($skuMap): array {
                if (is_array($m['card'] ?? null) && ($m['card']['kind'] ?? '') === 'product') {
                    $pid = (string) ($m['card']['product_id'] ?? '');
                    if ($pid !== '' && isset($skuMap[$pid])) {
                        $m['card']['title'] = $skuMap[$pid]['title'];
                        $m['card']['sku'] = $skuMap[$pid]['sku'];
                        $m['content'] = 'Kartu Produk: '.$skuMap[$pid]['title'];
                    }
                }

                return $m;
            }, $res['messages']);
        }

        $res['buyer_context'] = $this->resolveTikTokBuyerContext($channel, $buyerName, $buyerId, $canViewFinancials);

        return $res;
    }

    /**
     * Kirim balasan teks atau kartu interaktif ke pembeli TikTok Shop.
     *
     * @param  array<string, mixed>  $cardData
     * @return array<string, mixed>
     */
    public function sendTikTokReply(
        string $conversationId,
        string $content,
        ?User $actor,
        string $type = 'TEXT',
        array $cardData = [],
    ): array {
        $channel = $this->activeTikTokChannel();
        if ($channel === null) {
            return ['ok' => false, 'scope_missing' => false, 'message_id' => null, 'message' => 'Akun TikTok Shop belum aktif.'];
        }

        $res = $this->tiktok->sendBuyerCsMessage($channel, $conversationId, $content, $type, $cardData);
        if ($res['ok'] && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Inbox CS Pembeli',
                message: "Membalas chat pembeli TikTok Shop (#{$conversationId})",
                publicMessage: 'Membalas chat pembeli TikTok Shop',
                link: '/web-chat?channel=tiktok&conversation='.rawurlencode($conversationId),
                action: 'cs.tiktok.reply',
            );
        }

        return $res;
    }

    /**
     * Unggah foto bukti/produk dan kirim langsung sebagai pesan IMAGE ke pembeli TikTok Shop.
     *
     * @return array<string, mixed>
     */
    public function uploadAndSendTikTokImage(string $conversationId, UploadedFile $file, ?User $actor): array
    {
        $channel = $this->activeTikTokChannel();
        if ($channel === null) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Akun TikTok Shop belum aktif.'];
        }

        $upload = $this->tiktok->uploadBuyerCsImage(
            channel: $channel,
            filePath: $file->getRealPath() ?: $file->getPathname(),
            fileName: $file->getClientOriginalName() ?: 'foto-cs.jpg',
            mimeType: $file->getMimeType() ?: 'image/jpeg',
        );
        if (! ($upload['ok'] ?? false) || empty($upload['url'])) {
            return $upload;
        }

        $send = $this->tiktok->sendBuyerCsMessage($channel, $conversationId, '', 'IMAGE', [
            'url' => $upload['url'],
            'width' => $upload['width'],
            'height' => $upload['height'],
        ]);

        if (($send['ok'] ?? false) && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Inbox CS Pembeli',
                message: "Mengirim foto ke chat pembeli TikTok Shop (#{$conversationId})",
                publicMessage: 'Mengirim foto ke pembeli TikTok Shop',
                link: '/web-chat?channel=tiktok&conversation='.rawurlencode($conversationId),
                action: 'cs.tiktok.reply',
            );
        }

        return [
            ...$send,
            'image_url' => $upload['url'],
        ];
    }

    /**
     * Mulai atau buka percakapan CS TikTok Shop berdasarkan pesanan CRM atau `buyer_user_id`.
     *
     * @return array<string, mixed>
     */
    public function startTikTokConversation(?int $orderId, ?string $buyerUserId, ?User $actor): array
    {
        $channel = $this->activeTikTokChannel();
        if ($channel === null) {
            return ['ok' => false, 'scope_missing' => false, 'conversation_id' => null, 'message' => 'Akun TikTok Shop belum aktif.'];
        }

        $resolvedBuyerId = trim((string) ($buyerUserId ?? ''));
        $orderNumber = null;

        if ($orderId !== null && $orderId > 0) {
            $order = OmnichannelOrder::query()->with('channel')->find($orderId);
            if ($order === null || $order->channel?->code !== ChannelCode::TikTok) {
                return ['ok' => false, 'scope_missing' => false, 'conversation_id' => null, 'message' => 'Pesanan TikTok Shop tidak ditemukan.'];
            }
            $orderNumber = $order->order_number;
            if ($resolvedBuyerId === '') {
                $raw = is_array($order->raw_payload) ? $order->raw_payload : [];
                $resolvedBuyerId = trim((string) (
                    $raw['buyer_uid']
                    ?? $raw['buyer_user_id']
                    ?? $raw['user_id']
                    ?? ''
                ));
            }
        }

        if ($resolvedBuyerId === '') {
            return [
                'ok' => false,
                'scope_missing' => false,
                'conversation_id' => null,
                'message' => 'ID pembeli TikTok Shop belum tersedia pada data pesanan ini. Anda tetap dapat mencari nama pembeli di Inbox CS TikTok Shop.',
            ];
        }

        $res = $this->tiktok->createBuyerCsConversation($channel, $resolvedBuyerId);
        if (($res['ok'] ?? false) && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Inbox CS Pembeli',
                message: 'Membuka chat pembeli TikTok Shop'.($orderNumber ? " untuk pesanan #{$orderNumber}" : ''),
                publicMessage: 'Membuka chat pembeli TikTok Shop',
                link: '/web-chat?channel=tiktok&conversation='.rawurlencode((string) ($res['conversation_id'] ?? '')),
                action: 'cs.tiktok.start',
            );
        }

        return $res;
    }

    /** @return array<string, mixed> */
    public function markTikTokConversationRead(string $conversationId): array
    {
        $channel = $this->activeTikTokChannel();
        if ($channel === null) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Akun TikTok Shop belum aktif.'];
        }

        return $this->tiktok->markBuyerCsConversationRead($channel, $conversationId);
    }

    /** @return array<string, mixed> */
    public function tiktokCsPerformance(int $days = 30): array
    {
        $channel = $this->activeTikTokChannel();
        if ($channel === null) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Akun TikTok Shop belum aktif.', 'performance' => null];
        }

        $days = max(7, min(30, $days));
        $end = now();
        $start = $end->copy()->subDays($days);

        return $this->tiktok->fetchBuyerCsPerformance($channel, $start, $end);
    }

    /**
     * Lacak perjalanan paket TikTok Shop secara real-time untuk 1 pesanan CRM (`seller.fulfillment.basic`).
     *
     * @return array<string, mixed>
     */
    public function tiktokOrderTracking(OmnichannelOrder $order): array
    {
        $order->loadMissing('channel');
        if ($order->channel?->code !== ChannelCode::TikTok) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'Pelacakan real-time ini khusus pesanan TikTok Shop.', 'tracking' => []];
        }

        $channel = $order->channel;
        $res = $this->tiktok->fetchOrderTracking($channel, (string) $order->external_order_id);

        return [
            ...$res,
            'order_number' => $order->order_number,
            'shipping_provider' => $order->shipping_provider,
            'airwaybill_number' => $order->airwaybill_number,
            'status_label' => $order->status_unified->label(),
        ];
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

    /**
     * Susun draf balasan CS AI yang sadar konteks pesanan pembeli dan Pusat Pengetahuan JUNSO (patuh BPOM).
     *
     * @param  array<string, mixed>  $orderContext
     * @return array{ok: bool, reply: string, provider: string}
     */
    public function draftAiCsReply(
        string $channelLabel,
        string $buyerName,
        string $lastMessage,
        array $orderContext = [],
    ): array {
        $cleanBuyer = trim($buyerName) !== '' ? trim($buyerName) : 'Kak';
        $kbSnippets = $this->knowledgeSnippets();
        $orderLines = [];
        if (! empty($orderContext['order_number'])) {
            $orderLines[] = 'Nomor Pesanan: #'.$orderContext['order_number'];
        }
        if (! empty($orderContext['status_label'])) {
            $orderLines[] = 'Status Pesanan: '.$orderContext['status_label'];
        }
        if (! empty($orderContext['shipping_provider']) || ! empty($orderContext['airwaybill_number'])) {
            $orderLines[] = 'Pengiriman: '.trim(($orderContext['shipping_provider'] ?? '').' '.($orderContext['airwaybill_number'] ?? ''));
        }
        if (! empty($orderContext['items_summary'])) {
            $orderLines[] = 'Produk Dipesan: '.$orderContext['items_summary'];
        }

        if (! app()->runningUnitTests()) {
            $prompt = implode("\n", array_filter([
                JunsoMarketingBrain::platformCore('cs_agent', false),
                '',
                "Kamu adalah Customer Service resmi brand skincare pria JUNSO STORE di kanal {$channelLabel}.",
                'Tulis 1 balasan singkat (maksimal 3 kalimat), ramah, sopan, solutif, dalam Bahasa Indonesia tanpa emoji berlebihan, tanpa simbol "&", dan patuh BPOM (dilarang membuat klaim medis/penyembuhan instan).',
                'Nama pembeli: '.$cleanBuyer,
                $orderLines !== [] ? "Konteks Pesanan Pembeli di CRM:\n- ".implode("\n- ", $orderLines) : '',
                $kbSnippets !== '' ? "Pusat Pengetahuan Produk JUNSO:\n{$kbSnippets}" : '',
                $lastMessage !== '' ? 'Pesan terakhir pembeli: '.$lastMessage : 'Sapa pembeli dengan ramah dan tawarkan bantuan produk atau pesanan.',
                'Balas JSON murni: {"reply": "isi balasan"}',
            ]));

            $res = $this->ai->promptJson($prompt, 'cs.omnichannel_reply');
            if (is_array($res) && is_string($res['reply'] ?? null) && trim($res['reply']) !== '') {
                return ['ok' => true, 'provider' => 'gemini', 'reply' => trim((string) $res['reply'])];
            }
        }

        // Fallback cerdas berbasis kata kunci pesan pembeli dan konteks pesanan nyata di CRM.
        $lower = mb_strtolower($lastMessage);
        if (! empty($orderContext['order_number']) && preg_match('/\b(resi|kirim|sampai|tracking|lacak|paket|kurir|status)\b/u', $lower)) {
            $awb = trim((string) ($orderContext['airwaybill_number'] ?? ''));
            $status = (string) ($orderContext['status_label'] ?? 'sedang diproses');
            $reply = $awb !== ''
                ? "Halo Kak {$cleanBuyer}, pesanan JUNSO #{$orderContext['order_number']} saat ini berstatus {$status} dengan nomor resi {$awb}. Kakak bisa pantau pergerakan paket secara berkala dan kabari kami bila ada kendala ya Kak."
                : "Halo Kak {$cleanBuyer}, pesanan JUNSO #{$orderContext['order_number']} saat ini berstatus {$status}. Tim gudang kami segera memproses pengiriman sesuai urutan antrean ya Kak.";

            return ['ok' => true, 'provider' => 'local', 'reply' => $reply];
        }

        if (preg_match('/\b(ready|stok|ada|tersedia)\b/u', $lower)) {
            return [
                'ok' => true,
                'provider' => 'local',
                'reply' => "Halo Kak {$cleanBuyer}, produk resmi JUNSO yang tampil di etalase saat ini tersedia dan siap diproses di hari yang sama sebelum batas jam kirim. Boleh kabari varian yang Kakak cari supaya kami bantu rekomendasikan yang paling cocok ya Kak.",
            ];
        }

        if (preg_match('/\b(rusak|bocor|pecah|salah|kurang|retur|refund|komplain)\b/u', $lower)) {
            return [
                'ok' => true,
                'provider' => 'local',
                'reply' => "Halo Kak {$cleanBuyer}, mohon maaf atas ketidaknyamanannya. Boleh kirimkan foto paket serta video unboxing tanpa jeda bersama nomor pesanan agar tim QC JUNSO segera membantu penanganannya ya Kak.",
            ];
        }

        if (preg_match('/\b(cara pakai|urutan|kulit|jerawat|berminyak|bpom|aman)\b/u', $lower)) {
            return [
                'ok' => true,
                'provider' => 'local',
                'reply' => "Halo Kak {$cleanBuyer}, seluruh produk JUNSO diformulasikan ringan untuk perawatan kulit pria harian dan sudah terdaftar resmi BPOM. Boleh info jenis kulit Kakak (berminyak, berjerawat, atau kering) agar kami bantu urutan pemakaian yang paling nyaman ya Kak.",
            ];
        }

        return [
            'ok' => true,
            'provider' => 'local',
            'reply' => "Halo Kak {$cleanBuyer}, terima kasih sudah menghubungi JUNSO STORE. Mohon informasikan nomor pesanan atau detail produk yang ingin ditanyakan agar tim kami bisa segera membantu.",
        ];
    }

    private function activeTikTokChannel(): ?Channel
    {
        return Channel::query()
            ->where('code', ChannelCode::TikTok->value)
            ->where('is_active', true)
            ->first();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentTikTokOrders(Channel $channel, bool $canViewFinancials): array
    {
        if (! Schema::hasTable('omnichannel_orders')) {
            return [];
        }

        return OmnichannelOrder::query()
            ->with('items:id,omnichannel_order_id,sku,product_name,qty')
            ->where('channel_id', $channel->id)
            ->latest('ordered_at')
            ->limit(60)
            ->get()
            ->map(static function (OmnichannelOrder $o) use ($canViewFinancials): array {
                $raw = is_array($o->raw_payload) ? $o->raw_payload : [];
                $itemsText = $o->items
                    ->map(static fn ($i): string => "{$i->product_name} (×{$i->qty})")
                    ->implode(', ');

                return [
                    'id' => $o->id,
                    'external_order_id' => (string) $o->external_order_id,
                    'order_number' => (string) $o->order_number,
                    'buyer_name' => (string) ($o->buyer_name ?: 'Pembeli TikTok'),
                    'buyer_user_id' => trim((string) ($raw['buyer_uid'] ?? $raw['buyer_user_id'] ?? $raw['user_id'] ?? '')) ?: null,
                    'shipping_city' => $o->shipping_city,
                    'status_unified' => $o->status_unified->value,
                    'status_label' => $o->status_unified->label(),
                    'shipping_provider' => $o->shipping_provider,
                    'airwaybill_number' => $o->airwaybill_number,
                    'items_count' => (int) $o->items->sum('qty'),
                    'items_summary' => Str::limit($itemsText, 120),
                    'gross_amount' => $canViewFinancials ? (int) $o->gross_amount : null,
                    'ordered_at' => $o->ordered_at?->toIso8601String(),
                ];
            })
            ->all();
    }

    /**
     * Cocokkan profil pembeli TikTok Shop dengan riwayat pesanan dan komplain QC di CRM JUNSO.
     *
     * @return array{orders: list<array<string, mixed>>, complaints: list<array<string, mixed>>}
     */
    private function resolveTikTokBuyerContext(
        Channel $channel,
        ?string $buyerName,
        ?string $buyerId,
        bool $canViewFinancials,
    ): array {
        $orders = [];
        $complaints = [];
        $cleanName = trim((string) ($buyerName ?? ''));
        $cleanUid = trim((string) ($buyerId ?? ''));

        if (Schema::hasTable('omnichannel_orders') && ($cleanName !== '' || $cleanUid !== '')) {
            $candidates = OmnichannelOrder::query()
                ->with('items:id,omnichannel_order_id,sku,product_name,qty')
                ->where('channel_id', $channel->id)
                ->latest('ordered_at')
                ->limit(100)
                ->get();

            $nameLower = mb_strtolower($cleanName);
            $orderIds = [];

            foreach ($candidates as $o) {
                $raw = is_array($o->raw_payload) ? $o->raw_payload : [];
                $rawUid = trim((string) ($raw['buyer_uid'] ?? $raw['buyer_user_id'] ?? $raw['user_id'] ?? ''));
                $oNameLower = mb_strtolower(trim((string) ($o->buyer_name ?? '')));

                $uidMatch = $cleanUid !== '' && $rawUid !== '' && $rawUid === $cleanUid;
                $nameMatch = $nameLower !== '' && $nameLower !== 'pembeli tiktok' && $oNameLower !== ''
                    && ($oNameLower === $nameLower || str_contains($oNameLower, $nameLower) || str_contains($nameLower, $oNameLower));

                if (! $uidMatch && ! $nameMatch) {
                    continue;
                }

                $orderIds[] = (string) $o->external_order_id;
                $itemsText = $o->items->map(static fn ($i): string => "{$i->product_name} (×{$i->qty})")->implode(', ');
                $orders[] = [
                    'id' => $o->id,
                    'external_order_id' => (string) $o->external_order_id,
                    'order_number' => (string) $o->order_number,
                    'status_unified' => $o->status_unified->value,
                    'status_label' => $o->status_unified->label(),
                    'shipping_provider' => $o->shipping_provider,
                    'airwaybill_number' => $o->airwaybill_number,
                    'shipping_city' => $o->shipping_city,
                    'items_count' => (int) $o->items->sum('qty'),
                    'items_summary' => Str::limit($itemsText, 140),
                    'gross_amount' => $canViewFinancials ? (int) $o->gross_amount : null,
                    'ordered_at' => $o->ordered_at?->toIso8601String(),
                ];

                if (count($orders) >= 8) {
                    break;
                }
            }

            if ($orderIds !== [] && Schema::hasTable('qc_complaints')) {
                $q = QcComplaint::query()
                    ->where('channel', 'tiktok')
                    ->where(function ($sub) use ($orderIds): void {
                        foreach ($orderIds as $oid) {
                            $sub->orWhere('description', 'like', "%{$oid}%");
                        }
                    })
                    ->latest('id')
                    ->limit(5)
                    ->get(['id', 'batch_code', 'product_name', 'category', 'status', 'description', 'reported_on']);

                $complaints = $q->map(static fn (QcComplaint $c): array => [
                    'id' => $c->id,
                    'batch_code' => $c->batch_code,
                    'product_name' => $c->product_name,
                    'category' => $c->category,
                    'status' => $c->status,
                    'description' => Str::limit((string) $c->description, 140),
                    'reported_on' => (string) $c->reported_on,
                ])->all();
            }
        }

        return [
            'orders' => $orders,
            'complaints' => $complaints,
        ];
    }

    /** @return list<array{product_id: string, title: string, sku: string|null, stock: int|null}> */
    private function tiktokCatalogProducts(Channel $channel): array
    {
        if (! Schema::hasTable('channel_listings')) {
            return [];
        }

        return ChannelListing::query()
            ->with('masterSku:id,sku,name,stock_on_hand')
            ->where('channel_id', $channel->id)
            ->whereNotNull('external_product_id')
            ->orderByDesc('is_active')
            ->limit(40)
            ->get(['external_product_id', 'external_sku', 'external_name', 'last_synced_stock', 'master_sku_id'])
            ->unique('external_product_id')
            ->map(static fn (ChannelListing $row): array => [
                'product_id' => trim((string) $row->external_product_id),
                'title' => trim((string) ($row->external_name ?: $row->masterSku?->name ?: 'Produk JUNSO')),
                'sku' => $row->masterSku?->sku ?? ($row->external_sku ?: null),
                'stock' => $row->last_synced_stock ?? $row->masterSku?->stock_on_hand,
            ])
            ->values()
            ->all();
    }

    /** @return array<string, array{title: string, sku: string|null}> */
    private function tiktokListingSkuMap(Channel $channel): array
    {
        $map = [];
        foreach ($this->tiktokCatalogProducts($channel) as $p) {
            if ($p['product_id'] !== '') {
                $map[$p['product_id']] = ['title' => $p['title'], 'sku' => $p['sku']];
            }
        }

        return $map;
    }

    private function knowledgeSnippets(): string
    {
        if (! Schema::hasTable('knowledge_entries')) {
            return '';
        }

        return KnowledgeEntry::query()
            ->where('is_active', true)
            ->orderByDesc('updated_at')
            ->limit(5)
            ->get(['title', 'content'])
            ->map(static fn (KnowledgeEntry $k): string => '- '.$k->title.': '.Str::limit(preg_replace('/\s+/', ' ', (string) $k->content) ?? '', 150))
            ->implode("\n");
    }
}
