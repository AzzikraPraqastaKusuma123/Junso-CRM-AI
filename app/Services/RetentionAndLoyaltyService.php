<?php

namespace App\Services;

use App\Enums\RfmSegment;
use App\Enums\UnifiedOrderStatus;
use App\Models\CrmCustomer;
use App\Models\LoyaltyClaim;
use App\Models\OmnichannelOrder;
use App\Models\RetentionCampaign;
use App\Models\RetentionLog;
use App\Models\User;
use App\Services\WaGateway\WaGatewayFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Automasi Retensi Pelanggan (RFM Win-Back / Repurchase 30-45 Hari)
 * dan Klaim Poin / Garansi Lintas Kanal (Shopee/TikTok -> Repeat Order ke Website junso.id).
 */
class RetentionAndLoyaltyService
{
    /** Satu pesan untuk semua gagal verifikasi klaim, supaya orang lain tidak bisa menebak nomor pesanan mana yang ada. */
    public const CLAIM_MISMATCH_MESSAGE = 'Data tidak cocok. Pastikan nomor pesanan, nomor WhatsApp, dan Nama Lengkap sama dengan data pesanan. Bila masih gagal, hubungi CS JUNSO dengan bukti pesanan.';

    /** Batas salah per nomor pesanan dari alamat mana pun, lalu dikunci selama CLAIM_LOCK_SECONDS. */
    public const CLAIM_MAX_FAILURES = 5;

    public const CLAIM_LOCK_SECONDS = 3600;

    public function __construct(
        private readonly WaGatewayFactory $waFactory,
        private readonly ActivityService $activity,
    ) {}

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $campaigns = Schema::hasTable('retention_campaigns')
            ? RetentionCampaign::query()->latest('id')->get()->map(static fn (RetentionCampaign $c): array => [
                'id' => $c->id,
                'name' => $c->name,
                'trigger_type' => $c->trigger_type,
                'min_days_since_order' => $c->min_days_since_order,
                'max_days_since_order' => $c->max_days_since_order,
                'voucher_code' => $c->voucher_code,
                'discount_label' => $c->discount_label,
                'message_template' => $c->message_template,
                'channel' => $c->channel,
                'is_active' => $c->is_active,
                'sent_count' => $c->sent_count,
                'last_run_at' => $c->last_run_at?->toIso8601String(),
            ])->all()
            : [];

        $claims = Schema::hasTable('loyalty_claims')
            ? LoyaltyClaim::query()->latest('claimed_at')->limit(50)->get()->map(static fn (LoyaltyClaim $l): array => [
                'id' => $l->id,
                'claim_code' => $l->claim_code,
                'order_number' => $l->order_number,
                'channel_code' => $l->channel_code,
                'buyer_name' => $l->buyer_name,
                'phone_normalized' => $l->phone_normalized,
                'email' => $l->email,
                'points_awarded' => $l->points_awarded,
                'voucher_code' => $l->voucher_code,
                'status' => $l->status,
                'claimed_at' => $l->claimed_at?->toIso8601String(),
            ])->all()
            : [];

        $recentLogs = Schema::hasTable('retention_logs')
            ? RetentionLog::query()->with(['campaign:id,name', 'customer:id,name'])->latest('id')->limit(30)->get()->map(static fn (RetentionLog $r): array => [
                'id' => $r->id,
                'campaign_name' => $r->campaign?->name ?? '-',
                'customer_name' => $r->customer?->name ?? 'Pelanggan',
                'phone' => $r->phone,
                'voucher_code' => $r->voucher_code,
                'status' => $r->status,
                'sent_at' => $r->sent_at?->toIso8601String(),
            ])->all()
            : [];

        return [
            'ok' => true,
            'claim_public_url' => url('/klaim-poin'),
            'wa_ready' => $this->waFactory->make() !== null,
            'campaigns' => $campaigns,
            'claims' => $claims,
            'logs' => $recentLogs,
        ];
    }

    /** @param array<string, mixed> $data */
    public function storeCampaign(array $data, ?User $actor): RetentionCampaign
    {
        return RetentionCampaign::query()->create([
            'name' => trim((string) $data['name']),
            'trigger_type' => (string) $data['trigger_type'],
            'min_days_since_order' => max(0, (int) ($data['min_days_since_order'] ?? 30)),
            'max_days_since_order' => isset($data['max_days_since_order']) && $data['max_days_since_order'] !== '' ? (int) $data['max_days_since_order'] : null,
            'voucher_code' => ! empty($data['voucher_code']) ? strtoupper(trim((string) $data['voucher_code'])) : null,
            'discount_label' => ! empty($data['discount_label']) ? trim((string) $data['discount_label']) : null,
            'message_template' => trim((string) $data['message_template']),
            'channel' => (string) ($data['channel'] ?? 'wa_private'),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_by' => $actor?->id,
        ]);
    }

    /**
     * Eksekusi satu kampanye retensi (dengan deduplikasi 30 hari agar pelanggan tidak di-spam).
     *
     * @return array{ok: bool, matched: int, sent: int, queued: int, message: string}
     */
    public function runCampaign(RetentionCampaign $campaign, ?User $actor = null, bool $dryRun = false): array
    {
        $minDate = now()->subDays(max(0, (int) $campaign->min_days_since_order));
        $maxDate = $campaign->max_days_since_order !== null ? now()->subDays((int) $campaign->max_days_since_order) : null;

        $q = CrmCustomer::query()
            ->whereNotNull('phone_normalized')
            ->where('phone_normalized', '!=', '')
            ->whereNotNull('last_order_at')
            ->where('last_order_at', '<=', $minDate);

        if ($maxDate !== null) {
            $q->where('last_order_at', '>=', $maxDate);
        }

        if ($campaign->trigger_type === 'at_risk_45d') {
            $q->whereIn('rfm_segment', [RfmSegment::AtRisk->value, RfmSegment::Hibernating->value]);
        } elseif ($campaign->trigger_type === 'vip_reward') {
            $q->whereIn('rfm_segment', [RfmSegment::Champions->value, RfmSegment::LoyalVip->value]);
        }

        $candidates = $q->limit(50)->get();
        $recentlyContactedIds = RetentionLog::query()
            ->where('retention_campaign_id', $campaign->id)
            ->where('created_at', '>=', now()->subDays(30))
            ->pluck('crm_customer_id')
            ->filter()
            ->all();

        $eligible = $candidates->reject(fn (CrmCustomer $c) => in_array($c->id, $recentlyContactedIds, true))->values();

        if ($dryRun) {
            return [
                'ok' => true,
                'matched' => $eligible->count(),
                'sent' => 0,
                'queued' => 0,
                'message' => "{$eligible->count()} pelanggan memenuhi syarat untuk kampanye \"{$campaign->name}\".",
            ];
        }

        $gateway = $campaign->channel === 'wa_private' ? $this->waFactory->make() : null;
        $sent = 0;
        $queued = 0;

        foreach ($eligible as $customer) {
            $body = str_replace(
                ['{nama}', '{voucher}', '{diskon}', '{link}'],
                [
                    $customer->name ?: 'Kak',
                    $campaign->voucher_code ?: 'JUNSOVIP',
                    $campaign->discount_label ?: 'diskon khusus',
                    url('/klaim-poin'),
                ],
                $campaign->message_template,
            );

            $status = 'queued';
            $err = null;
            if ($gateway !== null) {
                $res = $gateway->sendPrivateMessage((string) $customer->phone_normalized, $body);
                if ($res['ok']) {
                    $status = 'sent';
                    $sent++;
                } else {
                    $status = 'failed';
                    $err = mb_substr((string) $res['message'], 0, 250);
                }
            } else {
                $queued++;
            }

            RetentionLog::query()->create([
                'retention_campaign_id' => $campaign->id,
                'crm_customer_id' => $customer->id,
                'phone' => $customer->phone_normalized,
                'voucher_code' => $campaign->voucher_code,
                'message_body' => $body,
                'status' => $status,
                'error_message' => $err,
                'sent_at' => $status === 'sent' ? now() : null,
            ]);
        }

        $campaign->update([
            'sent_count' => (int) $campaign->sent_count + $sent,
            'last_run_at' => now(),
        ]);

        if ($actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Retensi Pelanggan',
                message: "Menjalankan kampanye retensi \"{$campaign->name}\": {$sent} terkirim, {$queued} antrean",
                publicMessage: "Menjalankan kampanye retensi \"{$campaign->name}\"",
                link: '/customers',
                action: 'retention.campaign.run',
            );
        }

        return [
            'ok' => true,
            'matched' => $eligible->count(),
            'sent' => $sent,
            'queued' => $queued,
            'message' => $eligible->count() === 0
                ? 'Belum ada pelanggan baru yang memenuhi syarat pada jendela waktu kampanye ini.'
                : "Kampanye dijalankan untuk {$eligible->count()} pelanggan ({$sent} terkirim via WA, {$queued} dicatat antrean).",
        ];
    }

    /**
     * Jalankan semua kampanye retensi yang aktif (dipanggil scheduler harian).
     *
     * @return array{campaigns: int, campaigns_run: int, sent: int, queued: int}
     */
    public function runAllActive(bool $dryRun = false): array
    {
        if (! Schema::hasTable('retention_campaigns')) {
            return ['campaigns' => 0, 'campaigns_run' => 0, 'sent' => 0, 'queued' => 0];
        }

        $totalSent = 0;
        $totalQueued = 0;
        $list = RetentionCampaign::query()->where('is_active', true)->get();
        foreach ($list as $c) {
            $r = $this->runCampaign($c, null, $dryRun);
            $totalSent += $r['sent'];
            $totalQueued += $r['queued'];
        }

        return ['campaigns' => $list->count(), 'campaigns_run' => $list->count(), 'sent' => $totalSent, 'queued' => $totalQueued];
    }

    /**
     * Klaim poin dan voucher repeat order junso.id dari nomor pesanan Shopee/TikTok/Website.
     * Menolak klaim ganda untuk pesanan yang sama dan memverifikasi pesanan lunas asli.
     *
     * @return array{ok: bool, message: string, claim: array<string, mixed>|null}
     */
    public function submitPublicClaim(string $orderNumber, string $phone, ?string $email, ?string $buyerName): array
    {
        $cleanOrder = trim($orderNumber);
        $phoneNorm = CrmCustomer::normalizePhone($phone);
        if ($cleanOrder === '' || $phoneNorm === null) {
            return ['ok' => false, 'message' => 'Masukkan nomor pesanan dan nomor WhatsApp yang valid.', 'claim' => null];
        }

        // Kunci per nomor pesanan, berlaku dari alamat internet mana pun, supaya 4 angka HP tidak bisa ditebak beramai-ramai.
        $lockKey = 'loyalty-claim:'.sha1(strtolower($cleanOrder));
        if (RateLimiter::tooManyAttempts($lockKey, self::CLAIM_MAX_FAILURES)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($lockKey) / 60));

            return ['ok' => false, 'message' => "Terlalu banyak percobaan untuk nomor pesanan ini. Coba lagi {$minutes} menit lagi, atau hubungi CS JUNSO dengan bukti pesanan.", 'claim' => null];
        }

        $order = OmnichannelOrder::query()
            ->with(['channel:id,code,name', 'customer:id,phone_normalized'])
            ->where('order_number', $cleanOrder)
            ->orWhere('external_order_id', $cleanOrder)
            ->first();

        // Pemilik pesanan dibuktikan dulu. Pesanan yang tidak ada dan data yang tidak cocok mendapat pesan yang sama.
        if ($order === null || $this->verifyOrderOwnership($order, $phoneNorm, $buyerName) !== null) {
            RateLimiter::hit($lockKey, self::CLAIM_LOCK_SECONDS);

            return ['ok' => false, 'message' => self::CLAIM_MISMATCH_MESSAGE, 'claim' => null];
        }

        RateLimiter::clear($lockKey);

        if (in_array($order->status_unified, [UnifiedOrderStatus::Unpaid, UnifiedOrderStatus::Cancelled], true)) {
            return ['ok' => false, 'message' => 'Hanya pesanan yang sudah lunas/dikirim/selesai yang dapat diklaim poin Skin Club.', 'claim' => null];
        }

        $existing = LoyaltyClaim::query()->where('omnichannel_order_id', $order->id)->first();
        if ($existing !== null) {
            return [
                'ok' => false,
                'message' => 'Pesanan ini sudah pernah diklaim sebelumnya.',
                'claim' => null,
            ];
        }

        return DB::transaction(function () use ($order, $phoneNorm, $email, $buyerName): array {
            $displayName = trim((string) ($buyerName ?: $order->buyer_name ?: 'Member JUNSO'));
            $customer = CrmCustomer::query()->where('phone_normalized', $phoneNorm)->first();

            $points = max(25, (int) floor(max(0, (int) $order->gross_amount) / 10000));
            $voucherCode = 'JNSVIP-'.strtoupper(Str::random(6));
            $claimCode = 'JNS-CLM-'.strtoupper(Str::random(6));

            if ($customer === null) {
                $customer = CrmCustomer::query()->create([
                    'name' => $displayName,
                    'phone_normalized' => $phoneNorm,
                    'email' => $email ? trim($email) : null,
                    'city' => $order->shipping_city,
                    'membership_status' => 'active',
                    'points_balance' => $points,
                    'orders_count' => 1,
                    'total_spent' => (int) $order->gross_amount,
                    'last_order_at' => $order->ordered_at ?? now(),
                    'rfm_segment' => RfmSegment::NewCustomer,
                ]);
            } else {
                $customer->update([
                    'email' => $customer->email ?: ($email ? trim($email) : null),
                    'membership_status' => $customer->membership_status ?: 'active',
                    'points_balance' => (int) $customer->points_balance + $points,
                ]);
            }

            if ($order->crm_customer_id === null) {
                $order->update(['crm_customer_id' => $customer->id]);
            }

            $claim = LoyaltyClaim::query()->create([
                'claim_code' => $claimCode,
                'omnichannel_order_id' => $order->id,
                'order_number' => $order->order_number,
                'channel_code' => $order->channel?->code?->value ?? 'marketplace',
                'crm_customer_id' => $customer->id,
                'buyer_name' => $displayName,
                'phone_normalized' => $phoneNorm,
                'email' => $email ? trim($email) : null,
                'points_awarded' => $points,
                'voucher_code' => $voucherCode,
                'status' => 'approved',
                'claimed_at' => now(),
            ]);

            return [
                'ok' => true,
                'message' => "Selamat {$displayName}! Anda mendapatkan {$points} poin Skin Club dan voucher repeat order {$voucherCode} untuk belanja di junso.id.",
                'claim' => [
                    'claim_code' => $claim->claim_code,
                    'order_number' => $claim->order_number,
                    'points_awarded' => $claim->points_awarded,
                    'voucher_code' => $claim->voucher_code,
                    'total_points_balance' => (int) $customer->points_balance,
                ],
            ];
        });
    }

    /**
     * Cocokkan kepemilikan pesanan lewat 4 digit terakhir nomor HP (bila tidak disensor marketplace)
     * atau kecocokan kata nama penerima (bila nomor HP disensor/kosong di data marketplace).
     */
    private function verifyOrderOwnership(OmnichannelOrder $order, string $claimPhoneNorm, ?string $claimBuyerName): ?string
    {
        $rawOrderPhone = trim((string) ($order->buyer_phone ?: $order->customer?->phone_normalized ?: ''));
        $phoneHasMask = str_contains($rawOrderPhone, '*');

        if ($rawOrderPhone !== '' && ! $phoneHasMask) {
            $orderPhoneDigits = preg_replace('/\D+/', '', $rawOrderPhone) ?? '';
            $claimPhoneDigits = preg_replace('/\D+/', '', $claimPhoneNorm) ?? '';
            // Nomor lengkap dicocokkan 9 angka terakhir, supaya awalan 0, 62, atau +62 tetap dianggap sama.
            $tail = strlen($orderPhoneDigits) >= 9 && strlen($claimPhoneDigits) >= 9 ? 9 : 4;
            if (strlen($orderPhoneDigits) >= 4 && strlen($claimPhoneDigits) >= 4) {
                if (substr($orderPhoneDigits, -$tail) !== substr($claimPhoneDigits, -$tail)) {
                    return 'Nomor WhatsApp tidak cocok dengan data pesanan. Gunakan nomor HP yang terdaftar pada pesanan Anda.';
                }

                return null;
            }
        }

        $orderBuyer = trim((string) ($order->buyer_name ?? ''));
        $givenName = strtolower(trim((string) ($claimBuyerName ?? '')));

        if ($orderBuyer !== '' && ! str_contains($orderBuyer, '*')) {
            $orderTokens = array_values(array_filter(
                preg_split('/[^a-z0-9]+/i', strtolower($orderBuyer)) ?: [],
                static fn (string $t): bool => strlen($t) >= 3,
            ));

            if ($orderTokens !== []) {
                if ($givenName === '') {
                    return 'Masukkan Nama Lengkap sesuai nama penerima pada pesanan untuk verifikasi klaim.';
                }

                $matched = false;
                foreach ($orderTokens as $token) {
                    if (str_contains($givenName, $token)) {
                        $matched = true;
                        break;
                    }
                }

                if (! $matched) {
                    return 'Nama penerima tidak cocok dengan data pesanan. Pastikan Nama Lengkap sesuai dengan pesanan Anda.';
                }

                return null;
            }
        }

        // Pesanan marketplace tersensor (*): cocokkan karakter yang masih terlihat (akhiran nomor HP atau pola nama).
        $verifiedMasked = false;
        if ($rawOrderPhone !== '' && $phoneHasMask) {
            $claimPhoneDigits = preg_replace('/\D+/', '', $claimPhoneNorm) ?? '';
            if (preg_match('/(\d{2,4})$/', $rawOrderPhone, $m) === 1 && strlen($claimPhoneDigits) >= strlen($m[1])) {
                if (! str_ends_with($claimPhoneDigits, $m[1])) {
                    return 'Nomor WhatsApp tidak cocok dengan akhiran nomor pada pesanan.';
                }
                $verifiedMasked = true;
            }
        }

        if ($orderBuyer !== '' && str_contains($orderBuyer, '*')) {
            $visibleLetters = preg_replace('/[^a-z0-9]+/i', '', $orderBuyer) ?? '';
            if ($visibleLetters !== '') {
                if ($givenName === '') {
                    return 'Masukkan Nama Lengkap sesuai nama penerima pada pesanan untuk verifikasi klaim.';
                }
                $patternParts = array_map(
                    static fn (string $chunk): string => preg_quote($chunk, '/'),
                    preg_split('/\*+/', strtolower($orderBuyer)) ?: [],
                );
                $regex = '/^'.implode('.*', $patternParts).'$/i';
                if (preg_match($regex, $givenName) !== 1) {
                    return 'Nama penerima tidak cocok dengan data pesanan. Pastikan Nama Lengkap sesuai dengan pesanan Anda.';
                }
                $verifiedMasked = true;
            }
        }

        if (! $verifiedMasked) {
            return 'Data penerima pada pesanan ini disensor penuh oleh marketplace. Hubungi CS JUNSO dengan bukti pesanan untuk klaim poin.';
        }

        return null;
    }
}
