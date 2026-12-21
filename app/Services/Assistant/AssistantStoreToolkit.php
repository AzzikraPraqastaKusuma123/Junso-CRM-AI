<?php

namespace App\Services\Assistant;

use App\Enums\UserRole;
use App\Models\AssistantAction;
use App\Models\User;
use App\Models\WaGroupAnnouncement;
use App\Models\WaGroupSession;
use App\Services\ActivityService;
use App\Services\JunsoWebAdminService;
use App\Services\KnowledgeService;
use App\Services\WaGroupCommunityService;
use App\Services\WhatsAppGroupBotService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Alat AI asisten untuk website junso.id, bot grup WA, dan pusat pengetahuan.
 *
 * Alat baca langsung mengembalikan data ringkas. Alat usulan hanya membuat
 * AssistantAction berstatus pending; perubahan baru terjadi saat pengguna
 * menekan ACC, dan peran diperiksa ulang saat itu.
 */
class AssistantStoreToolkit
{
    public const ACTION_TYPES = ['web_accept_payment', 'wa_group_reply', 'wa_group_announcement'];

    public function __construct(
        private readonly JunsoWebAdminService $web,
        private readonly WaGroupCommunityService $community,
        private readonly WhatsAppGroupBotService $bot,
        private readonly KnowledgeService $knowledge,
        private readonly ActivityService $activity,
    ) {}

    public static function canManageStore(User $user): bool
    {
        return in_array($user->userRole(), [UserRole::Owner, UserRole::Administrator], true);
    }

    // ------------------------------------------------------------- Alat baca

    /** @return array<string, mixed> */
    public function websiteStatus(User $user): array
    {
        $this->requireManager($user);

        try {
            $summary = $this->web->get('/summary');
            $waiting = $this->web->get('/orders', ['status' => 'menunggu_verifikasi']);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'pesan' => 'Website junso.id belum bisa dihubungi: '.$e->getMessage()];
        }

        $orders = array_map(fn (array $o): array => [
            'pesanan_id' => $o['id'] ?? null,
            'nomor' => $o['order_number'] ?? null,
            'pelanggan' => $o['customer'] ?? null,
            'total' => $o['total'] ?? null,
            'bukti' => $o['proof_status'] ?? null,
            'dibuat' => $o['created_at'] ?? null,
        ], array_slice((array) ($waiting['data'] ?? []), 0, 10));

        return [
            'ok' => true,
            'ringkasan' => [
                'menunggu_pembayaran' => $summary['awaiting_payment'] ?? 0,
                'menunggu_verifikasi_transfer' => $summary['awaiting_verification'] ?? 0,
                'diproses' => $summary['processing'] ?? 0,
                'dikirim' => $summary['shipped'] ?? 0,
                'skin_club_menunggu' => $summary['memberships_pending'] ?? 0,
                'skin_club_aktif' => $summary['memberships_active'] ?? 0,
            ],
            'pesanan_menunggu_verifikasi' => $orders,
            'halaman' => '/website-admin',
        ];
    }

    /** @return array<string, mixed> */
    public function waGroupStatus(User $user): array
    {
        $this->requireManager($user);

        $groups = WaGroupSession::query()
            ->orderByDesc('last_message_at')
            ->limit(15)
            ->get()
            ->map(fn (WaGroupSession $s): array => [
                'grup_id' => $s->id,
                'nama' => $s->displayGroupName(),
                'disetujui' => (bool) $s->is_allowed,
                'mode' => $s->mode,
                'belum_dibaca' => (int) $s->unread_for_admin,
                'pesan_terakhir' => Str::limit((string) $s->last_message_preview, 120),
                'waktu_terakhir' => $s->last_message_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'bot_aktif' => $this->bot->isEnabled(),
            'rangkuman_7_hari' => $this->community->summary(7),
            'grup' => $groups,
            'pengumuman_terjadwal' => WaGroupAnnouncement::query()->where('status', WaGroupAnnouncement::STATUS_SCHEDULED)->count(),
            'halaman' => '/admin/wa-groups',
        ];
    }

    /** @return array<string, mixed> */
    public function searchKnowledge(string $question): array
    {
        $found = $this->knowledge->search($question, publicOnly: false, limit: 3);

        return $found === []
            ? ['ditemukan' => 0, 'pesan' => 'Belum ada pengetahuan yang cocok. Sarankan pengguna menambahkannya di halaman Pusat Pengetahuan.', 'halaman' => '/pengetahuan']
            : ['ditemukan' => count($found), 'hasil' => array_map(fn (array $r): array => [
                'judul' => $r['judul'],
                'isi' => Str::limit($r['isi'], 1200),
                'untuk' => $r['untuk'] === 'public' ? 'publik' : 'internal tim',
            ], $found), 'halaman' => '/pengetahuan'];
    }

    // ----------------------------------------------------------- Alat usulan

    public function proposeAcceptPayment(User $user, int $orderId): AssistantAction
    {
        $this->requireManager($user);

        try {
            $order = $this->web->get("/orders/{$orderId}");
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('Pesanan website tidak bisa dibaca: '.$e->getMessage());
        }
        $order = (array) ($order['order'] ?? $order);
        if (($order['status'] ?? null) !== 'menunggu_verifikasi') {
            throw new InvalidArgumentException('Pesanan ini tidak sedang menunggu verifikasi transfer.');
        }

        return AssistantAction::query()->create([
            'user_id' => $user->id,
            'type' => 'web_accept_payment',
            'payload' => [
                'order_id' => $orderId,
                'order_number' => (string) ($order['order_number'] ?? $orderId),
                'customer' => (string) ($order['customer'] ?? $order['shipping_recipient_name'] ?? '-'),
                'total' => $order['total'] ?? null,
            ],
        ]);
    }

    public function proposeWaReply(User $user, int $groupId, string $body): AssistantAction
    {
        $this->requireManager($user);
        $session = $this->approvedGroup($groupId);
        $body = trim($body);
        if ($body === '') {
            throw new InvalidArgumentException('Isi balasan kosong.');
        }

        return AssistantAction::query()->create([
            'user_id' => $user->id,
            'type' => 'wa_group_reply',
            'payload' => [
                'group_id' => $session->id,
                'group_name' => $session->displayGroupName(),
                'body' => Str::limit($body, 1500, ''),
            ],
        ]);
    }

    public function proposeWaAnnouncement(User $user, string $body, string $sendAt, ?int $groupId): AssistantAction
    {
        $this->requireManager($user);
        $body = trim($body);
        if ($body === '') {
            throw new InvalidArgumentException('Isi pengumuman kosong.');
        }

        $when = $this->parseWib($sendAt);
        $session = $groupId ? $this->approvedGroup($groupId) : null;

        return AssistantAction::query()->create([
            'user_id' => $user->id,
            'type' => 'wa_group_announcement',
            'payload' => [
                'group_id' => $session?->id,
                'group_name' => $session?->displayGroupName() ?? 'Semua grup yang disetujui',
                'body' => Str::limit($body, 2000, ''),
                'send_at' => $when->toIso8601String(),
            ],
        ]);
    }

    // ------------------------------------------------- Tampilan dan eksekusi

    /**
     * @param  array<string, mixed>  $p
     * @return array{0: string, 1: list<array{label: string, value: string}>, 2: string}
     */
    public function present(string $type, array $p): array
    {
        return match ($type) {
            'web_accept_payment' => [
                'Terima pembayaran pesanan website '.$p['order_number'],
                array_values(array_filter([
                    ['label' => 'Pelanggan', 'value' => $p['customer']],
                    $p['total'] !== null ? ['label' => 'Total', 'value' => 'Rp '.number_format((float) $p['total'], 0, ',', '.')] : null,
                    ['label' => 'Catatan', 'value' => 'Cek dulu bukti transfer di menu Admin Website sebelum ACC.'],
                ])),
                'ACC terima pembayaran',
            ],
            'wa_group_reply' => [
                'Balas di grup WA '.$p['group_name'],
                [['label' => 'Isi balasan', 'value' => $p['body']]],
                'ACC dan kirim ke grup',
            ],
            'wa_group_announcement' => [
                'Jadwalkan pengumuman grup WA',
                [
                    ['label' => 'Grup', 'value' => $p['group_name']],
                    ['label' => 'Waktu kirim', 'value' => Carbon::parse($p['send_at'])->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j M Y, H:i').' WIB'],
                    ['label' => 'Isi', 'value' => $p['body']],
                ],
                'ACC dan jadwalkan',
            ],
            default => ['Aksi', [], 'ACC'],
        };
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: string|null}
     */
    public function run(User $user, string $type, array $p): array
    {
        $this->requireManager($user);

        return match ($type) {
            'web_accept_payment' => $this->runAcceptPayment($user, $p),
            'wa_group_reply' => $this->runWaReply($user, $p),
            'wa_group_announcement' => $this->runWaAnnouncement($user, $p),
            default => throw new RuntimeException('Jenis aksi tidak dikenal.'),
        };
    }

    /** @param  array<string, mixed>  $p */
    private function runAcceptPayment(User $user, array $p): array
    {
        try {
            $result = $this->web->post("/orders/{$p['order_id']}/accept");
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage());
        }

        $this->activity->record($user, 'Admin Website', "Menerima pembayaran pesanan website {$p['order_number']} lewat AI asisten", null, '/website-admin', null, null, 'assistant.web_accept_payment');

        return ['message' => (string) ($result['message'] ?? "Pembayaran {$p['order_number']} diterima."), 'link' => '/website-admin'];
    }

    /** @param  array<string, mixed>  $p */
    private function runWaReply(User $user, array $p): array
    {
        $session = $this->approvedGroup((int) $p['group_id']);
        $msg = $this->bot->sendAdminReply($session, $user, (string) $p['body']);
        $delivered = (bool) ($msg->meta['delivered'] ?? false);

        $this->activity->record($user, 'Grup WA', 'Membalas grup WA '.$session->displayGroupName().' lewat AI asisten: '.Str::limit((string) $p['body'], 80), null, '/admin/wa-groups?session='.$session->id, null, null, 'assistant.wa_group_reply');

        if (! $delivered) {
            throw new InvalidArgumentException('Balasan tersimpan tetapi gagal terkirim ke WhatsApp: '.($msg->meta['delivery_message'] ?? 'gerbang belum siap').'.');
        }

        return ['message' => 'Balasan terkirim ke grup '.$session->displayGroupName().'.', 'link' => '/admin/wa-groups?session='.$session->id];
    }

    /** @param  array<string, mixed>  $p */
    private function runWaAnnouncement(User $user, array $p): array
    {
        $sendAt = Carbon::parse($p['send_at']);
        if ($sendAt->lt(now()->subMinute())) {
            throw new InvalidArgumentException('Waktu kirim sudah lewat. Minta asisten menyiapkan ulang dengan waktu baru.');
        }
        if ($p['group_id'] !== null) {
            $this->approvedGroup((int) $p['group_id']);
        }

        WaGroupAnnouncement::query()->create([
            'wa_group_session_id' => $p['group_id'],
            'body' => (string) $p['body'],
            'send_at' => $sendAt->utc(),
            'status' => WaGroupAnnouncement::STATUS_SCHEDULED,
            'created_by' => $user->id,
        ]);

        $wib = $sendAt->copy()->setTimezone('Asia/Jakarta')->format('d/m H:i');
        $this->activity->record($user, 'Grup WA', "Menjadwalkan pengumuman grup WA untuk {$wib} WIB lewat AI asisten", null, '/admin/wa-groups', null, null, 'assistant.wa_group_announcement');

        return ['message' => "Pengumuman dijadwalkan {$wib} WIB.", 'link' => '/admin/wa-groups'];
    }

    // -------------------------------------------------------------- Bantuan

    private function requireManager(User $user): void
    {
        if (! self::canManageStore($user)) {
            throw new InvalidArgumentException('Hanya Owner dan Administrator yang boleh memakai alat ini.');
        }
    }

    private function approvedGroup(int $id): WaGroupSession
    {
        $session = WaGroupSession::query()->find($id);
        if ($session === null || ! $session->is_allowed) {
            throw new InvalidArgumentException('Grup WA tidak ditemukan atau belum disetujui.');
        }

        return $session;
    }

    private function parseWib(string $value): Carbon
    {
        try {
            $when = Carbon::parse(str_replace('T', ' ', trim($value)), 'Asia/Jakarta')->utc();
        } catch (Throwable) {
            throw new InvalidArgumentException('Format waktu tidak dikenali. Pakai YYYY-MM-DD HH:MM.');
        }
        if ($when->lt(now()->subMinute())) {
            throw new InvalidArgumentException('Waktu kirim sudah lewat.');
        }

        return $when;
    }
}
