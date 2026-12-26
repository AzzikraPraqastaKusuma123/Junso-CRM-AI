<?php

namespace App\Services;

use App\Models\CrmSetting;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Langkah menyambungkan bot grup komunitas di hosting, dengan status yang terbaca sendiri.
 * Juga mencatat pesan terakhir dari gerbang: kapan, hasilnya, dan nama datanya saja,
 * tanpa isi pesan, supaya Administrator tahu alamat webhook sudah benar.
 */
class WaGroupSetupService
{
    public const LAST_WEBHOOK_KEY = 'wa-group:last-webhook';

    public function __construct(
        private readonly CrmSettingsService $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordWebhook(string $result, array $payload = [], ?string $provider = null): void
    {
        try {
            $fields = array_values(array_filter(
                array_map(fn ($k): string => mb_substr((string) $k, 0, 40), array_keys($payload)),
                fn (string $k): bool => $k !== '' && $k !== 'secret',
            ));

            Cache::forever(self::LAST_WEBHOOK_KEY, [
                'at' => now()->toIso8601String(),
                'result' => $result,
                'provider' => $provider,
                'fields' => array_slice($fields, 0, 25),
            ]);
        } catch (Throwable) {
            // Catatan ini hanya bantuan; gagal menyimpan tidak boleh mengganggu webhook.
        }
    }

    /** @return array{at: string, result: string, provider: string|null, fields: list<string>}|null */
    public function lastWebhook(): ?array
    {
        $last = Cache::get(self::LAST_WEBHOOK_KEY);

        return is_array($last) ? $last : null;
    }

    /**
     * @return list<array{key: string, title: string, body: string, ok: bool, warn: string|null}>
     */
    public function checklist(): array
    {
        $appUrl = (string) config('app.url');
        $host = strtolower((string) parse_url($appUrl, PHP_URL_HOST));
        $isPublic = str_starts_with(strtolower($appUrl), 'https://')
            && $host !== ''
            && ! in_array($host, ['localhost', '127.0.0.1'], true)
            && ! str_starts_with($host, '192.168.')
            && ! str_starts_with($host, '10.')
            && ! str_contains($host, 'ngrok');

        $tokenSet = trim((string) $this->settings->get('wa_group_token')) !== '';
        $secretSet = trim((string) $this->settings->get('wa_group_webhook_secret')) !== '';
        $enabled = filter_var($this->settings->get('wa_group_enabled'), FILTER_VALIDATE_BOOL);
        $provider = strtolower(trim((string) $this->settings->get('wa_group_provider'))) ?: 'fonnte';
        $aiProvider = strtolower(trim((string) $this->settings->get('ai_provider')));
        $aiReady = in_array($aiProvider, ['gemini', 'openai'], true) && trim((string) $this->settings->get('ai_api_key')) !== '';

        $last = $this->lastWebhook();
        $lastAt = $last !== null ? Carbon::parse($last['at']) : null;
        $recent = $lastAt !== null && $lastAt->greaterThan(now()->subDays(7));
        $webhookOk = $recent && in_array($last['result'], ['received', 'not_group', 'disabled', 'duplicate', 'private_check'], true);
        $webhookWarn = match (true) {
            $last === null => null,
            $last['result'] === 'secret_wrong' => 'Pesan dari gerbang masuk, tapi kunci pengaman di alamat webhook tidak cocok dengan yang disimpan di CRM.',
            $last['result'] === 'secret_missing' => 'Pesan dari gerbang masuk, tapi kunci pengaman webhook belum disimpan di CRM.',
            $last['result'] === 'error' => 'Pesan dari gerbang masuk, tapi gagal dibaca. Kirim nama data di catatan bawah ke tim IT.',
            default => null,
        };

        $groups = WaGroupSession::query()->count();
        $approved = WaGroupSession::query()->where('is_allowed', true)->count();
        $grouplessWarn = $webhookOk && $groups === 0 && ($last['result'] ?? '') === 'not_group'
            ? 'Pesan yang masuk bukan dari grup. Kirim pesan di grup komunitas, bukan chat pribadi.'
            : null;

        $delivered = WaGroupMessage::query()
            ->whereIn('sender_type', [WaGroupMessage::SENDER_BOT, WaGroupMessage::SENDER_ADMIN])
            ->latest('id')
            ->limit(20)
            ->get(['meta'])
            ->contains(fn (WaGroupMessage $m): bool => (bool) ($m->meta['delivered'] ?? false));

        $heartbeat = null;
        try {
            $raw = CrmSetting::get('scheduler_last_heartbeat_at');
            $heartbeat = is_string($raw) && $raw !== '' ? Carbon::parse($raw) : null;
        } catch (Throwable) {
            $heartbeat = null;
        }
        $schedulerOk = $heartbeat !== null && $heartbeat->greaterThan(now()->subMinutes(10));

        $gatewayName = $provider === 'wablas' ? 'Wablas' : 'Fonnte';

        return [
            [
                'key' => 'online',
                'title' => 'CRM online dengan HTTPS',
                'body' => 'Gerbang WhatsApp hanya bisa mengirim pesan ke alamat internet publik, jadi langkah ini dikerjakan di hosting. Alamat CRM sekarang: '.($appUrl !== '' ? $appUrl : 'belum diatur').'.',
                'ok' => $isPublic,
                'warn' => $isPublic ? null : 'Alamat CRM masih lokal. Lanjutkan langkah berikutnya setelah CRM diunggah ke hosting.',
            ],
            [
                'key' => 'number',
                'title' => "Nomor WA khusus bot dan akun {$gatewayName}",
                'body' => "Pakai nomor baru khusus bot, jangan nomor toko atau nomor pribadi. Daftarkan di {$gatewayName}, sambungkan dengan scan QR, lalu salin tokennya.",
                'ok' => $tokenSet,
                'warn' => null,
            ],
            [
                'key' => 'token',
                'title' => 'Isi token dan kunci pengaman di CRM',
                'body' => 'Di kartu Pengaturan bot grup: pilih gerbang, tempel token, tekan Buat kunci acak, lalu Simpan pengaturan.',
                'ok' => $tokenSet && $secretSet,
                'warn' => null,
            ],
            [
                'key' => 'webhook',
                'title' => "Pasang alamat webhook di {$gatewayName}",
                'body' => $provider === 'wablas'
                    ? 'Salin alamat webhook lengkap dari kartu Pengaturan bot grup, lalu tempel di pengaturan webhook perangkat Wablas.'
                    : 'Salin alamat webhook lengkap dari kartu Pengaturan bot grup. Di Fonnte buka menu Device, ubah perangkat bot, tempel di kolom Webhook, dan nyalakan Autoread.',
                'ok' => $webhookOk,
                'warn' => $webhookWarn,
            ],
            [
                'key' => 'enabled',
                'title' => 'Nyalakan bot',
                'body' => 'Centang Nyalakan bot grup WhatsApp di kartu Pengaturan, lalu simpan.',
                'ok' => $enabled,
                'warn' => null,
            ],
            [
                'key' => 'group',
                'title' => 'Masukkan nomor bot ke grup komunitas',
                'body' => 'Tambahkan nomor bot sebagai anggota grup, lalu kirim satu pesan apa saja di grup. Grup akan muncul di daftar Grup di bawah.',
                'ok' => $groups > 0,
                'warn' => $grouplessWarn,
            ],
            [
                'key' => 'approve',
                'title' => 'Setujui grup',
                'body' => 'Bot belum menjawab di grup baru sampai disetujui. Tekan Setujui pada grup di daftar Grup.',
                'ok' => $approved > 0,
                'warn' => null,
            ],
            [
                'key' => 'test',
                'title' => 'Kirim pesan uji',
                'body' => 'Pilih grup yang sudah disetujui lalu tekan Kirim pesan uji. Kalau pesan muncul di grup WhatsApp, sambungan dua arah sudah berhasil.',
                'ok' => $delivered,
                'warn' => null,
            ],
            [
                'key' => 'ai',
                'title' => 'AI untuk jawaban konsultasi',
                'body' => $aiReady
                    ? 'Mesin AI sudah diisi di Setelan API. Bot menjawab konsultasi dengan AI.'
                    : 'Mesin AI belum diisi di Setelan API. Bot tetap jalan, tapi hanya menjawab perintah # dan pertanyaan sederhana dari katalog.',
                'ok' => $aiReady,
                'warn' => null,
            ],
            [
                'key' => 'scheduler',
                'title' => 'Penjadwal berjalan',
                'body' => 'Pengumuman terjadwal dan rangkuman mingguan butuh cron hosting yang menjalankan php artisan schedule:run setiap menit.',
                'ok' => $schedulerOk,
                'warn' => $heartbeat === null
                    ? null
                    : ($schedulerOk ? null : 'Penjadwal terakhir berjalan '.$heartbeat->diffForHumans().'. Periksa cron di hosting.'),
            ],
        ];
    }
}
