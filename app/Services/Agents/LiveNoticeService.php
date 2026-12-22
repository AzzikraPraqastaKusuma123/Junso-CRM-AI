<?php

namespace App\Services\Agents;

use App\Models\LiveNotice;
use App\Models\LiveSchedule;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Models\WaGroupAnnouncement;
use App\Services\AiInsightService;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Pengumuman LIVE ke pengikut. AI menulis draf untuk tiap tahap dan kanal, tim menyetujui sekali,
 * lalu mesin posting mengirim 3 jam sebelum, 30 menit sebelum, dan saat LIVE dimulai.
 * Notifikasi push LIVE ke HP pengikut tidak bisa lewat API; TikTok mengirimnya sendiri.
 */
class LiveNoticeService
{
    public const TZ = 'Asia/Jakarta';

    /** Jadwal LIVE yang dibuatkan draf otomatis: mulai lebih dari 35 menit lagi dan paling lama 2 hari lagi. */
    private const AUTO_FROM_MINUTES = 35;

    private const AUTO_UNTIL_HOURS = 48;

    public function __construct(
        private readonly AiInsightService $ai,
        private readonly PostingBellService $bells,
    ) {}

    /** Buat draf untuk jadwal LIVE yang akan datang dan belum punya pengumuman. */
    public function autoDraft(): int
    {
        $schedules = LiveSchedule::query()
            ->where('status', 'scheduled')
            ->whereBetween('scheduled_at', [now()->addMinutes(self::AUTO_FROM_MINUTES), now()->addHours(self::AUTO_UNTIL_HOURS)])
            ->whereNotIn('id', LiveNotice::query()->select('live_schedule_id'))
            ->orderBy('scheduled_at')
            ->limit(10)
            ->get();

        foreach ($schedules as $schedule) {
            $notice = $this->draftFor($schedule);
            $at = $schedule->scheduled_at->copy()->timezone(self::TZ);
            $this->bells->liveNoticeReady($notice->id, "Pengumuman LIVE {$schedule->host_name} ".$at->translatedFormat('l, j M').' pukul '.$at->format('H.i').' WIB siap disetujui. Unggah poster agar Instagram ikut diumumkan.');
        }

        return $schedules->count();
    }

    public function draftFor(LiveSchedule $schedule): LiveNotice
    {
        [$drafts, $engine] = $this->write($schedule);

        return LiveNotice::query()->firstOrCreate(
            ['live_schedule_id' => $schedule->id],
            [
                'status' => LiveNotice::DRAFT,
                'drafts' => $drafts,
                'platforms' => [SocialPost::FACEBOOK, SocialPost::THREADS, 'wa'],
                'ai_engine' => $engine,
            ],
        );
    }

    /**
     * @return array{0: array<string, array<string, string>>, 1: string}
     */
    private function write(LiveSchedule $schedule): array
    {
        $at = $schedule->scheduled_at->copy()->timezone(self::TZ);
        $when = $at->translatedFormat('l, j F').' jam '.$at->format('H.i').' WIB';
        $where = $this->platformLabel((string) $schedule->platform);
        $theme = $schedule->title ? " Tema: {$schedule->title}." : '';
        $link = $schedule->live_url ? " Tonton di {$schedule->live_url}" : " Cari akun Junso di {$where}.";

        $template = [
            SocialBroadcast::KIND_TEASER => [
                SocialPost::INSTAGRAM => "Nanti {$when}, Junso LIVE di {$where} bareng {$schedule->host_name}.{$theme} Ada promo khusus selama LIVE. Pasang pengingat ya!",
                SocialPost::FACEBOOK => "Jangan lupa, Junso LIVE di {$where} {$when} bersama {$schedule->host_name}.{$theme} Promo khusus hanya selama LIVE.",
                SocialPost::THREADS => "Nanti {$when} kita LIVE di {$where}.{$theme} Mau tanya soal perawatan wajah pria? Tanyakan langsung pas LIVE.",
                'wa' => '',
            ],
            SocialBroadcast::KIND_SOON => [
                SocialPost::INSTAGRAM => "30 menit lagi LIVE di {$where}!",
                SocialPost::FACEBOOK => "30 menit lagi Junso LIVE di {$where} bersama {$schedule->host_name}.{$link}",
                SocialPost::THREADS => "30 menit lagi LIVE di {$where}. Siapkan pertanyaanmu.{$link}",
                'wa' => "Halo kak semua! 30 menit lagi JUNSO LIVE di {$where} bersama {$schedule->host_name}.{$theme} Ada promo khusus selama LIVE.{$link}",
            ],
            SocialBroadcast::KIND_STARTED => [
                SocialPost::INSTAGRAM => "Sedang LIVE sekarang di {$where}!",
                SocialPost::FACEBOOK => "Junso sedang LIVE sekarang di {$where}.{$link}",
                SocialPost::THREADS => "Kami sedang LIVE sekarang di {$where}. Mampir yuk.{$link}",
                'wa' => "JUNSO sedang LIVE sekarang di {$where}! Yuk gabung, ada promo khusus selama LIVE.{$link}",
            ],
        ];

        try {
            $raw = $this->ai->promptJson(
                "Kamu admin media sosial Junso, brand perawatan wajah pria. Tulis ulang pengumuman LIVE berikut agar lebih menarik, santai, dan sopan.\n"
                .'Aturan: jangan menjanjikan hasil medis atau diskon yang tidak disebut, jangan mengubah jam, tanggal, nama host, atau tautan. '
                ."Threads dan Instagram Story maksimal 300 karakter, grup WA maksimal 500 karakter.\n"
                .'Draf: '.json_encode($template, JSON_UNESCAPED_UNICODE)."\n"
                .'Balas JSON dengan struktur yang sama persis.',
                'agent.live_notice',
            );
        } catch (Throwable) {
            $raw = null;
        }

        if (! is_array($raw)) {
            return [$template, 'template'];
        }

        $drafts = $template;
        $changed = false;
        foreach ($template as $stage => $channels) {
            foreach ($channels as $channel => $text) {
                $new = trim((string) ($raw[$stage][$channel] ?? ''));
                if ($text !== '' && $new !== '') {
                    $drafts[$stage][$channel] = mb_substr($new, 0, $channel === 'wa' || $channel === SocialPost::FACEBOOK ? 1000 : 480);
                    $changed = true;
                }
            }
        }

        return [$drafts, $changed ? 'gemini' : 'template'];
    }

    /**
     * Setujui paket pengumuman. Tahap yang jamnya sudah lewat dilewati.
     *
     * @param  list<string>  $channels
     * @param  array<string, array<string, string>>  $drafts
     */
    public function approve(LiveNotice $notice, User $user, array $channels, array $drafts): void
    {
        if ($notice->status !== LiveNotice::DRAFT) {
            throw new RuntimeException('Pengumuman ini sudah disetujui atau dibatalkan.');
        }
        $schedule = $notice->schedule;
        if ($schedule === null || ! in_array($schedule->status, ['scheduled', 'started'], true)) {
            throw new RuntimeException('Jadwal LIVE ini sudah dibatalkan atau terlewat.');
        }

        $channels = array_values(array_intersect(LiveNotice::CHANNELS, $channels));
        if ($channels === []) {
            throw new RuntimeException('Pilih minimal satu kanal pengumuman.');
        }
        if (in_array(SocialPost::INSTAGRAM, $channels, true) && $notice->poster_path === null) {
            throw new RuntimeException('Instagram hanya menerima gambar. Unggah poster LIVE dulu atau hapus centang Instagram.');
        }

        $merged = $notice->drafts;
        foreach ($drafts as $stage => $texts) {
            foreach ((array) $texts as $channel => $text) {
                if (isset($merged[$stage][$channel])) {
                    $merged[$stage][$channel] = mb_substr(trim((string) $text), 0, 1000);
                }
            }
        }

        DB::transaction(function () use ($notice, $user, $channels, $merged, $schedule): void {
            $waIds = [];
            foreach (LiveNotice::STAGES as $stage => $before) {
                $at = $before === null ? null : $schedule->scheduled_at->copy()->subMinutes($before);
                if ($at !== null && $at->lt(now()->addMinutes(2))) {
                    continue;
                }

                foreach ($channels as $channel) {
                    $text = (string) ($merged[$stage][$channel] ?? '');
                    if ($channel === 'wa') {
                        if ($stage === SocialBroadcast::KIND_SOON && $text !== '') {
                            $waIds[] = WaGroupAnnouncement::query()->create([
                                'body' => $text,
                                'send_at' => $at,
                                'status' => WaGroupAnnouncement::STATUS_SCHEDULED,
                                'created_by' => $user->id,
                            ])->id;
                        }

                        continue;
                    }
                    if ($text === '') {
                        continue;
                    }

                    SocialBroadcast::query()->create([
                        'kind' => $stage,
                        'format' => $this->format($channel, $stage, $notice->poster_path !== null),
                        'platform' => $channel,
                        'title' => 'LIVE '.$schedule->host_name,
                        'caption' => $text,
                        'images' => $notice->poster_path ? [$notice->poster_path] : null,
                        'scheduled_at' => $at,
                        'status' => $at === null ? SocialBroadcast::WAITING_LIVE : SocialBroadcast::SCHEDULED,
                        'live_notice_id' => $notice->id,
                        'created_by' => $user->id,
                    ]);
                }
            }

            $notice->forceFill([
                'status' => LiveNotice::APPROVED,
                'drafts' => $merged,
                'platforms' => $channels,
                'wa_announcement_ids' => $waIds,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ])->save();
        });

        if ($schedule->status === 'started') {
            $this->announceStarted($notice->refresh());
        }
    }

    private function format(string $channel, string $stage, bool $hasPoster): string
    {
        if ($channel === SocialPost::INSTAGRAM) {
            return $stage === SocialBroadcast::KIND_TEASER ? SocialBroadcast::FOTO : SocialBroadcast::STORY;
        }

        return $hasPoster && $stage === SocialBroadcast::KIND_TEASER ? SocialBroadcast::FOTO : SocialBroadcast::TEKS;
    }

    /**
     * Kirim tahap "Sedang LIVE sekarang". Otomatis saat sinkron TikTok menandai jadwal mulai,
     * atau ditekan tim untuk LIVE di platform yang tidak terdeteksi otomatis.
     */
    public function announceStarted(LiveNotice $notice, ?User $user = null): int
    {
        if ($notice->status !== LiveNotice::APPROVED || $notice->started_at !== null) {
            return 0;
        }

        $count = SocialBroadcast::query()
            ->where('live_notice_id', $notice->id)
            ->where('status', SocialBroadcast::WAITING_LIVE)
            ->update(['status' => SocialBroadcast::SCHEDULED, 'scheduled_at' => now()]);

        $wa = (string) ($notice->drafts[SocialBroadcast::KIND_STARTED]['wa'] ?? '');
        $ids = (array) ($notice->wa_announcement_ids ?? []);
        if (in_array('wa', (array) $notice->platforms, true) && $wa !== '') {
            $ids[] = WaGroupAnnouncement::query()->create([
                'body' => $wa,
                'send_at' => now(),
                'status' => WaGroupAnnouncement::STATUS_SCHEDULED,
                'created_by' => $user?->id ?? $notice->approved_by,
            ])->id;
            $count++;
        }

        // LIVE sudah mulai: pengingat 30 menit yang belum terkirim tidak relevan lagi.
        SocialBroadcast::query()->where('live_notice_id', $notice->id)
            ->whereIn('kind', [SocialBroadcast::KIND_TEASER, SocialBroadcast::KIND_SOON])
            ->where('status', SocialBroadcast::SCHEDULED)
            ->update(['status' => SocialBroadcast::CANCELLED]);

        $notice->forceFill(['started_at' => now(), 'wa_announcement_ids' => $ids])->save();

        return $count;
    }

    /** Dipanggil tiap menit: LIVE yang sudah mulai diumumkan, jadwal yang batal ikut dibatalkan. */
    public function tick(): int
    {
        $done = 0;
        $started = LiveNotice::query()
            ->where('status', LiveNotice::APPROVED)
            ->whereNull('started_at')
            ->whereHas('schedule', fn ($q) => $q->where('status', 'started'))
            ->get();
        foreach ($started as $notice) {
            $done += $this->announceStarted($notice);
        }

        $cancelled = LiveNotice::query()
            ->where('status', '!=', LiveNotice::CANCELLED)
            ->whereHas('schedule', fn ($q) => $q->where('status', 'cancelled'))
            ->get();
        foreach ($cancelled as $notice) {
            $this->cancel($notice);
            $done++;
        }

        // LIVE yang tidak pernah terdeteksi mulai: pengumuman "Sedang LIVE" dibatalkan 3 jam setelah jadwal.
        SocialBroadcast::query()
            ->where('status', SocialBroadcast::WAITING_LIVE)
            ->whereHas('notice.schedule', fn ($q) => $q->where('scheduled_at', '<', now()->subHours(3)))
            ->update(['status' => SocialBroadcast::CANCELLED, 'last_error' => 'LIVE tidak terdeteksi dimulai.']);

        return $done;
    }

    public function cancel(LiveNotice $notice): void
    {
        SocialBroadcast::query()->where('live_notice_id', $notice->id)
            ->whereIn('status', [SocialBroadcast::SCHEDULED, SocialBroadcast::WAITING_LIVE])
            ->update(['status' => SocialBroadcast::CANCELLED]);
        WaGroupAnnouncement::query()->whereIn('id', (array) ($notice->wa_announcement_ids ?? []))
            ->where('status', WaGroupAnnouncement::STATUS_SCHEDULED)
            ->update(['status' => WaGroupAnnouncement::STATUS_CANCELLED]);
        $notice->forceFill(['status' => LiveNotice::CANCELLED])->save();
    }

    private function platformLabel(string $platform): string
    {
        return match (strtolower($platform)) {
            'tiktok' => 'TikTok',
            'shopee' => 'Shopee',
            'instagram' => 'Instagram',
            'facebook' => 'Facebook',
            'youtube' => 'YouTube',
            default => ucfirst($platform ?: 'TikTok'),
        };
    }
}
