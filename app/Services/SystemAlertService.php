<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\SystemAlert;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Pencatat & pengirim peringatan gangguan sistem real-time untuk Administrator
 * (API gagal, Webhook ditolak, token marketplace kedaluwarsa, push stok gagal).
 * Otomatis mengelompokkan error berulang (tanpa spam) dan memulihkan alert
 * begitu operasi yang sama kembali berhasil.
 */
class SystemAlertService
{
    private const EXTERNAL_COOLDOWN_MINUTES = 30;

    public function __construct(
        private readonly CrmSettingsService $settings,
    ) {}

    /**
     * Laporkan gangguan baru atau tambah hitungan kejadian pada alert aktif yang sama.
     *
     * @param  array<string, mixed>|null  $context
     */
    public function report(
        string $code,
        string $title,
        string $message,
        ?Channel $channel = null,
        string $severity = SystemAlert::SEVERITY_CRITICAL,
        ?string $actionHint = null,
        ?string $actionUrl = null,
        ?array $context = null,
        bool $notifyExternal = true,
    ): ?SystemAlert {
        if (! Schema::hasTable('system_alerts')) {
            return null;
        }

        $now = now();
        $channelId = $channel?->id;

        $existing = SystemAlert::query()
            ->where('status', SystemAlert::STATUS_OPEN)
            ->where('code', $code)
            ->when(
                $channelId !== null,
                fn ($q) => $q->where('channel_id', $channelId),
                fn ($q) => $q->whereNull('channel_id')
            )
            ->first();

        if ($existing !== null) {
            $existing->occurrences = $existing->occurrences + 1;
            $existing->severity = $severity;
            $existing->title = mb_substr($title, 0, 180);
            $existing->message = $message;
            $existing->action_hint = $actionHint ?? $existing->action_hint;
            $existing->action_url = $actionUrl ?? $existing->action_url;
            $existing->context = $context ?? $existing->context;
            $existing->last_occurred_at = $now;
            $existing->save();
            $alert = $existing;
        } else {
            $alert = SystemAlert::query()->create([
                'channel_id' => $channelId,
                'code' => mb_substr($code, 0, 80),
                'severity' => $severity,
                'title' => mb_substr($title, 0, 180),
                'message' => $message,
                'action_hint' => $actionHint,
                'action_url' => $actionUrl ?? '/channels',
                'status' => SystemAlert::STATUS_OPEN,
                'occurrences' => 1,
                'context' => $context,
                'first_occurred_at' => $now,
                'last_occurred_at' => $now,
            ]);
        }

        if ($notifyExternal && $this->shouldDispatchExternal($alert)) {
            $sent = $this->dispatchExternal($alert, $channel);
            if ($sent['telegram'] || $sent['email']) {
                $alert->update(['notified_at' => $now]);
            }
        }

        return $alert;
    }

    /**
     * Tandai alert aktif dengan kode tertentu selesai otomatis ketika koneksi/sinkron kembali normal.
     */
    public function resolveByCode(string $code, ?Channel $channel = null, ?string $note = null): int
    {
        if (! Schema::hasTable('system_alerts')) {
            return 0;
        }

        $query = SystemAlert::query()
            ->where('status', SystemAlert::STATUS_OPEN)
            ->where('code', $code);

        if ($channel !== null) {
            $query->where('channel_id', $channel->id);
        }

        return $query->update([
            'status' => SystemAlert::STATUS_RESOLVED,
            'resolved_at' => now(),
            'resolution_note' => mb_substr($note ?? 'Pulih otomatis setelah sinkronisasi berhasil.', 0, 255),
        ]);
    }

    public function resolve(SystemAlert $alert, User $admin, ?string $note = null): void
    {
        $alert->update([
            'status' => SystemAlert::STATUS_RESOLVED,
            'resolved_by' => $admin->id,
            'resolved_at' => now(),
            'resolution_note' => $note !== null && trim($note) !== ''
                ? mb_substr(trim($note), 0, 255)
                : 'Ditandai selesai oleh '.$admin->name.'.',
        ]);
    }

    public function resolveAll(User $admin): int
    {
        if (! Schema::hasTable('system_alerts')) {
            return 0;
        }

        return SystemAlert::query()
            ->where('status', SystemAlert::STATUS_OPEN)
            ->update([
                'status' => SystemAlert::STATUS_RESOLVED,
                'resolved_by' => $admin->id,
                'resolved_at' => now(),
                'resolution_note' => 'Semua alert ditandai selesai oleh '.$admin->name.'.',
            ]);
    }

    /**
     * Periksa masa berlaku token OAuth kanal marketplace (TikTok / Shopee).
     */
    public function checkTokenHealth(Channel $channel): void
    {
        if (! in_array($channel->code, [ChannelCode::TikTok, ChannelCode::Shopee], true)) {
            return;
        }

        $prefix = $channel->code->value;
        $label = $channel->code->label();

        if ((string) $channel->access_token === '' || $channel->token_expires_at === null) {
            return;
        }

        if ($channel->token_expires_at->lte(now())) {
            $this->report(
                code: "{$prefix}.token_expired",
                title: "Token API {$label} sudah kedaluwarsa",
                message: "Access token {$label} habis pada ".$channel->token_expires_at->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB. Sinkronisasi otomatis tidak dapat membaca data sebelum diperbarui.',
                channel: $channel,
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: "Buka Toko Online lalu klik Perbarui Token Sekarang atau Sambungkan Ulang Akun {$label}.",
                actionUrl: '/channels',
                context: ['expires_at' => $channel->token_expires_at->toIso8601String()],
            );
            $this->resolveByCode("{$prefix}.token_expiring", $channel, 'Digantikan oleh alert token kedaluwarsa.');

            return;
        }

        // Token akses Shopee memang hanya berumur 4 jam (diperpanjang otomatis tiap 30 menit):
        // jangan memicu spam alert "< 24 jam" pada token Shopee yang sehat; pantau refresh_token_expires_at bila tersedia.
        $isShopee = $prefix === 'shopee';
        $warningWindow = $isShopee ? now()->addMinutes(30) : now()->addDay();
        $refreshExpRaw = is_array($channel->credentials) ? ($channel->credentials['refresh_token_expires_at'] ?? null) : null;
        if ($isShopee && is_string($refreshExpRaw) && $refreshExpRaw !== '') {
            try {
                $refreshExp = \Illuminate\Support\Carbon::parse($refreshExpRaw);
                if ($refreshExp->lte(now()->addDays(5))) {
                    $this->report(
                        code: "{$prefix}.token_expiring",
                        title: "Refresh Token {$label} segera kedaluwarsa (< 5 hari)",
                        message: "Masa otorisasi 30 hari {$label} berakhir pada ".$refreshExp->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB. Sambungkan ulang toko Shopee agar sinkron tidak terhenti.',
                        channel: $channel,
                        severity: SystemAlert::SEVERITY_WARNING,
                        actionHint: 'Buka Toko Online lalu klik Sambungkan Ulang Akun Shopee.',
                        actionUrl: '/channels',
                        context: ['refresh_expires_at' => $refreshExp->toIso8601String()],
                    );
                    $this->resolveByCode("{$prefix}.token_expired", $channel, 'Token aktif.');

                    return;
                }
            } catch (Throwable) {
            }
        }

        if ($channel->token_expires_at->lte($warningWindow)) {
            $this->report(
                code: "{$prefix}.token_expiring",
                title: $isShopee ? "Token API {$label} segera kedaluwarsa (< 30 menit)" : "Token API {$label} segera kedaluwarsa (< 24 jam)",
                message: "Token {$label} akan berakhir pada ".$channel->token_expires_at->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB. Pastikan refresh token aktif.',
                channel: $channel,
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: "Cek koneksi di Toko Online atau klik Perbarui Token Sekarang pada kartu {$label}.",
                actionUrl: '/channels',
                context: ['expires_at' => $channel->token_expires_at->toIso8601String()],
            );
            $this->resolveByCode("{$prefix}.token_expired", $channel, 'Token kembali aktif.');

            return;
        }

        $this->resolveByCode("{$prefix}.token_expired", $channel, 'Token aktif dan valid.');
        $this->resolveByCode("{$prefix}.token_expiring", $channel, 'Token telah diperpanjang.');
    }

    /**
     * Ringkasan alert aktif untuk header real-time & dashboard Administrator.
     *
     * @return array{
     *     open_count: int,
     *     critical_count: int,
     *     warning_count: int,
     *     checked_at: string,
     *     alerts: list<array<string, mixed>>
     * }
     */
    public function summaryForAdmin(int $limit = 6, bool $includeActionUrls = true): array
    {
        if (! Schema::hasTable('system_alerts')) {
            return [
                'open_count' => 0,
                'critical_count' => 0,
                'warning_count' => 0,
                'checked_at' => now()->toIso8601String(),
                'alerts' => [],
            ];
        }

        $openCount = SystemAlert::query()->open()->count();
        $criticalCount = SystemAlert::query()->open()->where('severity', SystemAlert::SEVERITY_CRITICAL)->count();
        $warningCount = SystemAlert::query()->open()->where('severity', SystemAlert::SEVERITY_WARNING)->count();

        $alerts = SystemAlert::query()
            ->with('channel:id,code,name')
            ->open()
            ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
            ->latest('last_occurred_at')
            ->limit($limit)
            ->get()
            ->map(function (SystemAlert $a) use ($includeActionUrls): array {
                $row = $this->serializeAlert($a);
                if (! $includeActionUrls) {
                    $row['action_url'] = null;
                }

                return $row;
            })
            ->values()
            ->all();

        return [
            'open_count' => $openCount,
            'critical_count' => $criticalCount,
            'warning_count' => $warningCount,
            'checked_at' => now()->toIso8601String(),
            'alerts' => $alerts,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeAlert(SystemAlert $alert): array
    {
        return [
            'id' => $alert->id,
            'code' => $alert->code,
            'severity' => $alert->severity,
            'title' => $alert->title,
            'message' => $alert->message,
            'action_hint' => $alert->action_hint,
            'action_url' => $alert->action_url,
            'status' => $alert->status,
            'occurrences' => $alert->occurrences,
            'channel_id' => $alert->channel_id,
            'channel_code' => $alert->channel?->code->value,
            'channel_name' => $alert->channel?->name ?? 'Sistem',
            'first_occurred_at' => $alert->first_occurred_at?->toIso8601String(),
            'last_occurred_at' => $alert->last_occurred_at?->toIso8601String(),
            'notified_at' => $alert->notified_at?->toIso8601String(),
            'resolved_at' => $alert->resolved_at?->toIso8601String(),
            'resolver_name' => $alert->resolver?->name,
            'resolution_note' => $alert->resolution_note,
        ];
    }

    /**
     * Kirim notifikasi uji coba ke kanal eksternal Administrator (Telegram & Email) untuk verifikasi konfigurasi.
     *
     * @return array{ok: bool, telegram: string, email: string, message: string}
     */
    public function sendTestNotification(User $admin): array
    {
        $dummy = new SystemAlert([
            'code' => 'system.alert_test',
            'severity' => SystemAlert::SEVERITY_INFO,
            'title' => 'Uji Notifikasi Alert Administrator',
            'message' => "Tes berhasil dipicu oleh {$admin->name} pada ".now('Asia/Jakarta')->format('d M Y H:i:s').' WIB. Alert gangguan API, Webhook, dan Token siap masuk otomatis.',
            'action_hint' => 'Tidak perlu tindakan — ini hanya verifikasi saluran notifikasi.',
            'action_url' => '/admin/alerts',
            'occurrences' => 1,
            'last_occurred_at' => now(),
        ]);

        $telegramToken = trim((string) $this->settings->get('alert_telegram_bot_token'));
        $telegramChatId = trim((string) $this->settings->get('alert_telegram_chat_id'));
        $emailEnabled = (bool) $this->settings->get('alert_email_enabled');

        $telegramStatus = 'tidak dikonfigurasi';
        $emailStatus = 'nonaktif';
        $anySent = false;

        if ($telegramToken !== '' && $telegramChatId !== '') {
            $ok = $this->sendTelegram($telegramToken, $telegramChatId, $this->formatPlainText($dummy, null));
            $telegramStatus = $ok ? 'terkirim' : 'gagal (cek Token Bot / Chat ID)';
            $anySent = $anySent || $ok;
        }

        if ($emailEnabled) {
            $recipients = $this->resolveEmailRecipients();
            if ($recipients === []) {
                $emailStatus = 'tidak ada penerima email';
            } else {
                $ok = $this->sendEmail($recipients, '[Junso CRM] '.$dummy->title, $this->formatPlainText($dummy, null));
                $emailStatus = $ok ? 'terkirim ke '.count($recipients).' email' : 'gagal (cek konfigurasi SMTP/MAIL di .env)';
                $anySent = $anySent || $ok;
            }
        }

        $summary = "Alert real-time di dalam CRM aktif. Telegram: {$telegramStatus}. Email: {$emailStatus}.";

        return [
            'ok' => $anySent || ($telegramToken === '' && ! $emailEnabled),
            'telegram' => $telegramStatus,
            'email' => $emailStatus,
            'message' => $summary,
        ];
    }

    private function shouldDispatchExternal(SystemAlert $alert): bool
    {
        if ($alert->notified_at === null) {
            return true;
        }

        return $alert->notified_at->lte(now()->subMinutes(self::EXTERNAL_COOLDOWN_MINUTES));
    }

    /**
     * @return array{telegram: bool, email: bool}
     */
    private function dispatchExternal(SystemAlert $alert, ?Channel $channel): array
    {
        $sent = ['telegram' => false, 'email' => false];
        $body = $this->formatPlainText($alert, $channel);

        $telegramToken = trim((string) $this->settings->get('alert_telegram_bot_token'));
        $telegramChatId = trim((string) $this->settings->get('alert_telegram_chat_id'));
        if ($telegramToken !== '' && $telegramChatId !== '') {
            $sent['telegram'] = $this->sendTelegram($telegramToken, $telegramChatId, $body);
        }

        if ((bool) $this->settings->get('alert_email_enabled')) {
            $recipients = $this->resolveEmailRecipients();
            if ($recipients !== []) {
                $prefix = $alert->severity === SystemAlert::SEVERITY_CRITICAL ? '[KRITIS]' : '[PERINGATAN]';
                $sent['email'] = $this->sendEmail($recipients, "{$prefix} Junso CRM: {$alert->title}", $body);
            }
        }

        return $sent;
    }

    private function sendTelegram(string $botToken, string $chatId, string $text): bool
    {
        try {
            $res = Http::timeout(6)->post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
                'disable_web_page_preview' => true,
            ]);

            return $res->successful() && (bool) ($res->json('ok') ?? false);
        } catch (Throwable $e) {
            Log::warning('Gagal mengirim alert Telegram Administrator', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @param  list<string>  $recipients
     */
    private function sendEmail(array $recipients, string $subject, string $body): bool
    {
        try {
            Mail::raw($body, function ($message) use ($recipients, $subject): void {
                $message->to($recipients)->subject($subject);
            });

            return true;
        } catch (Throwable $e) {
            Log::warning('Gagal mengirim alert Email Administrator', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @return list<string>
     */
    private function resolveEmailRecipients(): array
    {
        $raw = trim((string) $this->settings->get('alert_email_recipients'));
        $emails = [];

        if ($raw !== '') {
            foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $item) {
                $item = trim($item);
                if ($item !== '' && filter_var($item, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = $item;
                }
            }
        }

        if ($emails !== []) {
            return array_values(array_unique($emails));
        }

        return User::query()
            ->where('role', UserRole::Administrator->value)
            ->where('is_active', true)
            ->whereNotNull('email')
            ->pluck('email')
            ->filter(fn ($e): bool => is_string($e) && filter_var($e, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }

    private function formatPlainText(SystemAlert $alert, ?Channel $channel): string
    {
        $level = match ($alert->severity) {
            SystemAlert::SEVERITY_CRITICAL => 'KRITIS',
            SystemAlert::SEVERITY_WARNING => 'PERINGATAN',
            default => 'INFO',
        };
        $channelName = $channel?->name ?? $alert->channel?->name ?? 'Sistem CRM';
        $time = ($alert->last_occurred_at ?? now())->timezone('Asia/Jakarta')->format('d M Y H:i:s').' WIB';

        $lines = [
            "[{$level}] Junso CRM — {$alert->title}",
            "Kanal: {$channelName}",
            "Waktu: {$time} (Kejadian ke-{$alert->occurrences})",
            '',
            $alert->message,
        ];

        if ($alert->action_hint) {
            $lines[] = '';
            $lines[] = 'Langkah perbaikan: '.$alert->action_hint;
        }

        $lines[] = '';
        $lines[] = 'Buka panel alert: '.url($alert->action_url ?: '/admin/alerts');

        return implode("\n", $lines);
    }
}
