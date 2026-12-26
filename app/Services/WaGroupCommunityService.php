<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\CrmCustomer;
use App\Models\LiveSchedule;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\WaGroupAnnouncement;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\WaGateway\WaGatewayFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fitur komunitas untuk bot grup WhatsApp:
 * - perintah singkat seperti #promo dan #stok, dijawab langsung dari data CRM tanpa AI;
 * - pengumuman terjadwal ke grup yang sudah disetujui;
 * - rangkuman mingguan isi grup untuk Owner dan Admin.
 */
class WaGroupCommunityService
{
    public const COMMANDS = [
        '#bantuan' => 'daftar perintah',
        '#promo' => 'promo yang sedang berjalan',
        '#stok' => 'cek stok dan harga, contoh: #stok serum',
        '#jadwallive' => 'jadwal LIVE terdekat',
        '#skinclub' => 'info Junso Skin Club',
        '#cekpesanan' => 'status pesanan terakhir, dikirim lewat chat pribadi',
    ];

    public function __construct(
        private readonly WebChatBotService $chat,
        private readonly WaGatewayFactory $gateways,
        private readonly CrmSettingsService $settings,
        private readonly ActivityService $activity,
        private readonly WaGroupSendGuard $sendGuard,
    ) {}

    /** Jeda acak antar grup saat pengumuman, dalam detik, supaya pola kirim tidak mirip spam. */
    public const ANNOUNCE_PAUSE_MIN = 4;

    public const ANNOUNCE_PAUSE_MAX = 9;

    /** Kata yang dikirim anggota lewat chat pribadi ke nomor bot untuk cek pesanan. */
    public const PRIVATE_CHECK_WORD = 'CEK';

    /**
     * Nomor anggota disembunyikan WhatsApp di grup tertentu: yang terkirim kode LID, bukan nomor HP.
     */
    public static function isHiddenNumber(?string $phone): bool
    {
        $raw = strtolower(trim((string) $phone));
        if ($raw === '' || str_contains($raw, '@lid')) {
            return true;
        }
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        return strlen($digits) < 9 || strlen($digits) > 15;
    }

    /** Chat pribadi berisi permintaan cek pesanan, misalnya "CEK" atau "#cekpesanan". */
    public function isPrivateCheck(string $body): bool
    {
        $t = mb_strtolower(trim($body));

        return in_array($t, ['cek', 'cek pesanan', 'cekpesanan', '#cekpesanan', '#cek'], true);
    }

    // ------------------------------------------------------------ Perintah

    public function isOrderCheck(string $body): bool
    {
        return $this->commandName($body) === '#cekpesanan';
    }

    /**
     * #cekpesanan: data pesanan HANYA untuk chat pribadi pengirim. Balasan grup
     * tidak pernah memuat nomor pesanan, isi, atau nominal.
     *
     * @return array{group: string, private: string|null}
     */
    public function orderCheck(string $senderPhone, string $senderName): array
    {
        $who = trim($senderName) !== '' ? trim($senderName) : 'kak';
        if (self::isHiddenNumber($senderPhone)) {
            return [
                'group' => "Kak {$who}, nomor kakak tersembunyi di grup ini, jadi pesanan belum bisa dicek di sini. Silakan ketuk nama bot ini lalu kirim chat pribadi berisi ".self::PRIVATE_CHECK_WORD.', nanti status pesanan dibalas di sana ya.',
                'private' => null,
            ];
        }
        $customer = $this->memberFor($senderPhone);
        if ($customer === null) {
            return [
                'group' => "Maaf {$who}, nomor ini belum tercatat sebagai pembeli JUNSO. Bila sudah pernah order dengan nomor lain, hubungi Admin lewat chat pribadi ya.",
                'private' => null,
            ];
        }

        $orders = $customer->orders()->with('channel:id,name')->limit(3)->get();
        if ($orders->isEmpty()) {
            return ['group' => "Maaf {$who}, belum ada pesanan yang tercatat untuk nomor ini.", 'private' => null];
        }

        $lines = $orders->map(function (OmnichannelOrder $o): string {
            $date = $o->ordered_at?->setTimezone('Asia/Jakarta')->format('d/m/Y') ?? '-';
            $resi = $o->airwaybill_number ? ", resi {$o->airwaybill_number}" : '';

            return "- {$o->order_number} ({$o->channel?->name}, {$date}): {$o->status_unified?->label()}{$resi}";
        })->implode("\n");

        return [
            'group' => "Siap {$who}, info pesanan sudah kami kirim lewat chat pribadi ya.",
            'private' => "Halo {$customer->name}, ini status pesanan terakhir Anda di JUNSO:\n{$lines}\n\nAda kendala? Balas pesan ini, Admin JUNSO siap bantu.",
        ];
    }

    /** Pelanggan CRM dengan nomor WA yang sama, untuk penanda anggota di panel. */
    public function memberFor(?string $phone): ?CrmCustomer
    {
        $normalized = CrmCustomer::normalizePhone($phone);
        if ($normalized === null || strlen($normalized) < 9) {
            return null;
        }

        return CrmCustomer::query()->where('phone_normalized', $normalized)->first();
    }

    /**
     * Penanda anggota untuk banyak nomor sekaligus.
     *
     * @param  iterable<string|null>  $phones
     * @return array<string, array{name: string, member_no: string|null, membership: string|null, segment: string|null}>
     */
    public function membersByPhone(iterable $phones): array
    {
        $map = [];
        foreach ($phones as $phone) {
            $n = CrmCustomer::normalizePhone($phone);
            if ($n !== null && strlen($n) >= 9) {
                $map[$n] = (string) $phone;
            }
        }
        if ($map === []) {
            return [];
        }

        $out = [];
        CrmCustomer::query()->whereIn('phone_normalized', array_keys($map))->get()
            ->each(function (CrmCustomer $c) use ($map, &$out): void {
                $out[$map[$c->phone_normalized]] = [
                    'name' => (string) $c->name,
                    'member_no' => $c->member_no,
                    'membership' => $c->membership_status,
                    'segment' => $c->rfm_segment,
                ];
            });

        return $out;
    }

    /** Pesan berisi tautan, untuk penjaga spam. */
    public function containsLink(string $body): bool
    {
        // Tautan ke website resmi sendiri tidak dihitung.
        $body = (string) preg_replace('~(https?://)?(www\.)?junso\.id\S*~i', '', $body);

        return preg_match('~(https?://|www\.|chat\.whatsapp\.com|wa\.me/|bit\.ly/|t\.me/|s\.id/|\b[a-z0-9-]+\.(com|id|net|xyz|io|co|link|shop|store|top)(/|\b))~i', $body) === 1;
    }

    public function isCommand(string $body): bool
    {
        return $this->commandName($body) !== null;
    }

    /** Jawaban perintah, atau null bila pesan bukan perintah. */
    public function commandReply(string $body): ?string
    {
        $name = $this->commandName($body);
        if ($name === null) {
            return null;
        }
        $arg = trim(mb_substr(trim($body), mb_strlen($name)));

        return match ($name) {
            '#bantuan', '#menu' => $this->helpText(),
            '#promo' => $this->promoText(),
            '#stok' => $this->stockText($arg),
            '#jadwallive' => $this->liveText(),
            '#skinclub' => $this->skinClubText(),
            '#cekpesanan' => 'Info pesanan dikirim lewat chat pribadi ke nomor yang terdaftar ya kak.',
        };
    }

    private function commandName(string $body): ?string
    {
        $lower = mb_strtolower(trim($body));
        foreach (['#bantuan', '#menu', '#promo', '#stok', '#jadwallive', '#skinclub', '#cekpesanan'] as $cmd) {
            if ($lower === $cmd || str_starts_with($lower, $cmd.' ')) {
                return $cmd;
            }
        }

        return null;
    }

    private function helpText(): string
    {
        $lines = ['*Perintah Bot JUNSO*'];
        foreach (self::COMMANDS as $cmd => $desc) {
            $lines[] = "{$cmd}: {$desc}";
        }
        $lines[] = 'Atau langsung tanya saja, misalnya: kak, sabun yang cocok untuk kulit berminyak apa?';

        return implode("\n", $lines);
    }

    private function promoText(): string
    {
        $catalog = $this->catalog();
        $lines = [];
        foreach ($catalog['promos'] as $promo) {
            $line = '• '.$promo['title'];
            if (! empty($promo['discount_percent'])) {
                $line .= " diskon {$promo['discount_percent']}%";
            }
            if (! empty($promo['ends_at'])) {
                $line .= ', berakhir '.$this->wib($promo['ends_at'])->translatedFormat('j M H:i').' WIB';
            }
            $lines[] = $line;
        }
        foreach ($catalog['products'] as $p) {
            if ($p['promo_price'] !== null && $p['in_stock'] && count($lines) < 8) {
                $lines[] = "• {$p['name']}: ".$this->rupiah($p['promo_price']).' dari '.$this->rupiah($p['price']);
            }
        }

        if ($lines === []) {
            return 'Belum ada promo yang berjalan saat ini. Pantau grup ini ya, promo baru akan diumumkan di sini.';
        }

        return "*Promo JUNSO hari ini*\n".implode("\n", $lines)."\nBelanja di ".$this->storeUrl();
    }

    private function stockText(string $query): string
    {
        $query = mb_strtolower(trim($query));
        if (mb_strlen($query) < 3) {
            return 'Ketik nama produknya ya, contoh: #stok serum';
        }

        $words = array_values(array_filter(preg_split('/\s+/u', $query) ?: [], fn (string $w): bool => mb_strlen($w) >= 3));
        $matches = array_values(array_filter($this->catalog()['products'], function (array $p) use ($words): bool {
            $name = mb_strtolower($p['name'].' '.($p['category'] ?? ''));
            foreach ($words as $w) {
                if (! str_contains($name, $w)) {
                    return false;
                }
            }

            return true;
        }));

        if ($matches === []) {
            return "Produk \"{$query}\" belum ketemu. Coba kata lain, atau ketik #promo untuk lihat produk promo.";
        }

        $lines = [];
        foreach (array_slice($matches, 0, 5) as $p) {
            $price = $p['promo_price'] !== null ? $this->rupiah($p['promo_price']).' promo' : $this->rupiah($p['price']);
            $lines[] = "• {$p['name']}: ".($p['in_stock'] ? "Tersedia, {$price}" : 'Sedang habis');
        }

        return implode("\n", $lines)."\nPesan di ".$this->storeUrl();
    }

    private function liveText(): string
    {
        $items = LiveSchedule::query()
            ->where('status', 'scheduled')
            ->where('scheduled_at', '>=', now()->subMinutes(30))
            ->orderBy('scheduled_at')
            ->limit(5)
            ->get();

        if ($items->isEmpty()) {
            return 'Belum ada jadwal LIVE terdekat. Nanti diumumkan di grup ini ya.';
        }

        $lines = ['*Jadwal LIVE JUNSO*'];
        foreach ($items as $live) {
            $lines[] = '• '.$this->wib($live->scheduled_at)->translatedFormat('D, j M H:i').' WIB · '.$this->platformLabel((string) $live->platform)
                .($live->title ? ' · '.$live->title : '');
        }

        return implode("\n", $lines);
    }

    private function skinClubText(): string
    {
        return "*Junso Skin Club*\nKeanggotaan khusus pelanggan JUNSO. Info manfaat lengkap dan pendaftaran ada di ".$this->storeUrl().'/club';
    }

    // ------------------------------------------------------- Pengumuman

    /** Isi pengumuman otomatis dari jadwal LIVE berikutnya, untuk diperiksa dulu sebelum dijadwalkan. */
    public function liveAnnouncementDraft(): ?array
    {
        $live = LiveSchedule::query()
            ->where('status', 'scheduled')
            ->where('scheduled_at', '>', now())
            ->orderBy('scheduled_at')
            ->first();
        if ($live === null) {
            return null;
        }

        $at = $this->wib($live->scheduled_at);
        $body = "Halo kak semua! JUNSO akan LIVE di {$this->platformLabel((string) $live->platform)} "
            .$at->translatedFormat('l, j F').' jam '.$at->format('H:i').' WIB.'
            .($live->title ? "\nTema: {$live->title}" : '')
            ."\nAda promo khusus selama LIVE, jangan sampai ketinggalan ya."
            .($live->live_url ? "\nTonton di: {$live->live_url}" : '');

        return [
            'body' => $body,
            // Kirim 30 menit sebelum LIVE, atau segera bila waktunya sudah lewat.
            'send_at' => $live->scheduled_at->copy()->subMinutes(30)->max(now()->addMinute())->toIso8601String(),
        ];
    }

    /** Kirim semua pengumuman yang sudah waktunya. Mengembalikan jumlah pengumuman yang diproses. */
    public function sendDueAnnouncements(): int
    {
        $due = WaGroupAnnouncement::query()
            ->where('status', WaGroupAnnouncement::STATUS_SCHEDULED)
            ->where('send_at', '<=', now())
            ->orderBy('send_at')
            ->limit(20)
            ->get();

        foreach ($due as $announcement) {
            // Kunci dulu supaya tidak terkirim dua kali bila penjadwal berjalan bersamaan.
            $locked = WaGroupAnnouncement::query()
                ->whereKey($announcement->id)
                ->where('status', WaGroupAnnouncement::STATUS_SCHEDULED)
                ->update(['status' => 'sending']);
            if ($locked === 0) {
                continue;
            }
            $this->deliver($announcement->refresh());
        }

        return $due->count();
    }

    private function deliver(WaGroupAnnouncement $announcement): void
    {
        $targets = $announcement->wa_group_session_id !== null
            ? WaGroupSession::query()->whereKey($announcement->wa_group_session_id)->where('is_allowed', true)->get()
            : WaGroupSession::query()->where('is_allowed', true)->where('mode', '!=', WaGroupSession::MODE_OFF)->get();

        $gateway = $this->gateways->make();
        $results = [];
        $okCount = 0;
        foreach ($targets->values() as $i => $session) {
            // Anti blokir: jeda acak antar grup dan batas kirim harian.
            if ($i > 0 && $gateway !== null) {
                Sleep::for(random_int(self::ANNOUNCE_PAUSE_MIN, self::ANNOUNCE_PAUSE_MAX))->seconds();
            }
            $sent = match (true) {
                $gateway === null => ['ok' => false, 'message' => 'Gerbang belum dikonfigurasi.'],
                ! $this->sendGuard->canAutoSend() => ['ok' => false, 'message' => 'Batas kirim harian bot tercapai.'],
                default => $this->safeSend(fn () => $gateway->sendGroupMessage($session->group_jid, $announcement->body)),
            };
            $results[] = ['group' => $session->displayGroupName(), 'ok' => $sent['ok'], 'message' => $sent['message']];
            if ($sent['ok']) {
                $okCount++;
            }

            $session->messages()->create([
                'sender_type' => WaGroupMessage::SENDER_ADMIN,
                'sender_user_id' => $announcement->created_by,
                'sender_name' => 'Pengumuman terjadwal',
                'body' => $announcement->body,
                'meta' => ['delivered' => $sent['ok'], 'delivery_message' => $sent['message'], 'announcement_id' => $announcement->id],
            ]);
            $session->update(['last_message_preview' => Str::limit($announcement->body, 200), 'last_message_at' => now()]);
            if ($sent['ok']) {
                $this->sendGuard->afterSend();
            }
        }

        $failed = $targets->isEmpty() || $okCount < $targets->count();
        $announcement->update([
            'status' => $okCount > 0 ? WaGroupAnnouncement::STATUS_SENT : WaGroupAnnouncement::STATUS_FAILED,
            'sent_at' => now(),
            'result' => $targets->isEmpty() ? [['group' => '-', 'ok' => false, 'message' => 'Tidak ada grup yang disetujui.']] : $results,
        ]);

        if ($failed) {
            $reason = $targets->isEmpty() ? 'tidak ada grup yang disetujui' : ($targets->count() - $okCount).' grup gagal dikirimi';
            foreach ([UserRole::Owner, UserRole::Administrator] as $role) {
                $this->activity->record(null, 'Grup WA', 'Pengumuman grup WA tidak terkirim penuh: '.$reason.'.', null, '/admin/wa-groups', null, $role, 'wa-group.announcement-failed');
            }
        }
    }

    /**
     * @param  callable(): array{ok: bool, message: string}  $send
     * @return array{ok: bool, message: string}
     */
    private function safeSend(callable $send): array
    {
        try {
            return $send();
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    // ------------------------------------------------ Rangkuman mingguan

    /**
     * Rangkuman isi grup dalam rentang hari tertentu.
     *
     * @return array{days: int, groups_active: int, member_messages: int, questions_answered: int, needs_admin: int, limited: int, top_products: list<array{name: string, count: int}>, needs_admin_samples: list<array{group: string, sender: string, body: string, at: string|null}>}
     */
    public function summary(int $days = 7): array
    {
        $since = now()->subDays($days);

        $members = WaGroupMessage::query()
            ->where('sender_type', WaGroupMessage::SENDER_MEMBER)
            ->where('created_at', '>=', $since)
            ->get(['id', 'wa_group_session_id', 'body', 'meta']);
        $bots = WaGroupMessage::query()
            ->where('sender_type', WaGroupMessage::SENDER_BOT)
            ->where('created_at', '>=', $since)
            ->get(['id', 'meta']);

        $needsAdminIds = $bots->filter(fn (WaGroupMessage $m): bool => (bool) ($m->meta['suggest_admin'] ?? false))
            ->map(fn (WaGroupMessage $m): int => (int) ($m->meta['reply_to'] ?? 0))
            ->filter()
            ->values()
            ->all();

        $limited = $members->filter(fn (WaGroupMessage $m): bool => in_array($m->meta['skipped'] ?? null, ['group_cooldown', 'sender_cooldown', 'hourly_limit'], true))->count();

        // Produk paling banyak disebut anggota.
        $names = MasterSku::query()->whereNotNull('product_name')->distinct()->pluck('product_name')
            ->map(fn ($n): string => trim((string) $n))
            ->filter(fn (string $n): bool => mb_strlen($n) >= 4)
            ->unique()
            ->values();
        $counts = [];
        foreach ($members as $m) {
            $body = mb_strtolower($m->body);
            foreach ($names as $name) {
                if (str_contains($body, mb_strtolower($name))) {
                    $counts[$name] = ($counts[$name] ?? 0) + 1;
                }
            }
        }
        arsort($counts);
        $top = [];
        foreach (array_slice($counts, 0, 5, true) as $name => $count) {
            $top[] = ['name' => (string) $name, 'count' => $count];
        }

        $samples = WaGroupMessage::query()
            ->with('session:id,group_name,group_jid')
            ->whereIn('id', array_slice($needsAdminIds, -5))
            ->orderByDesc('id')
            ->get()
            ->map(fn (WaGroupMessage $m): array => [
                'group' => $m->session?->displayGroupName() ?? '-',
                'sender' => (string) ($m->sender_name ?? 'Anggota'),
                'body' => Str::limit($m->body, 160),
                'at' => $m->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'days' => $days,
            'groups_active' => $members->pluck('wa_group_session_id')->unique()->count(),
            'member_messages' => $members->count(),
            'questions_answered' => $bots->count(),
            'needs_admin' => count($needsAdminIds),
            'limited' => $limited,
            'top_products' => $top,
            'needs_admin_samples' => $samples,
        ];
    }

    /** Kirim rangkuman mingguan ke lonceng Owner dan Admin. Tidak mengirim apa pun bila grup sepi. */
    public function notifyWeeklySummary(): bool
    {
        $s = $this->summary(7);
        if ($s['member_messages'] === 0) {
            return false;
        }

        $message = "Rangkuman grup WA 7 hari: {$s['member_messages']} pesan anggota dari {$s['groups_active']} grup, "
            ."{$s['questions_answered']} dijawab bot, {$s['needs_admin']} butuh Admin.";
        if ($s['top_products'] !== []) {
            $message .= ' Paling banyak ditanyakan: '.implode(', ', array_map(fn (array $p): string => "{$p['name']} {$p['count']}x", $s['top_products'])).'.';
        }

        foreach ([UserRole::Owner, UserRole::Administrator] as $role) {
            $this->activity->record(null, 'Grup WA', $message, null, '/admin/wa-groups', null, $role, 'wa-group.weekly-summary');
        }

        return true;
    }

    // ------------------------------------------------------------ Bantuan

    /** @return array{products: list<array<string, mixed>>, promos: list<array<string, mixed>>} */
    private function catalog(): array
    {
        try {
            return $this->chat->loadLiveCatalog();
        } catch (Throwable) {
            return ['products' => [], 'promos' => []];
        }
    }

    private function storeUrl(): string
    {
        $url = rtrim(trim((string) $this->settings->get('junso_web_base_url')), '/');

        return $url !== '' ? $url : 'https://junso.id';
    }

    private function rupiah(int $amount): string
    {
        return 'Rp '.number_format($amount, 0, ',', '.');
    }

    private function wib(mixed $value): Carbon
    {
        return Carbon::parse($value)->setTimezone('Asia/Jakarta')->locale('id');
    }

    private function platformLabel(string $platform): string
    {
        return match (strtolower($platform)) {
            'tiktok', 'tiktok_shop' => 'TikTok',
            'shopee', 'shopee_live' => 'Shopee',
            'instagram', 'ig' => 'Instagram',
            'facebook', 'fb' => 'Facebook',
            'youtube' => 'YouTube',
            '' => 'LIVE',
            default => Str::headline($platform),
        };
    }
}
