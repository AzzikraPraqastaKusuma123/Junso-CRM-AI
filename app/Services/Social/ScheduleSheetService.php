<?php

namespace App\Services\Social;

use App\Models\AiScheduleSlot;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Agents\AiScheduleService;
use App\Support\XlsxBook;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Spreadsheet jadwal konten: tab Meta berisi bagian Facebook, Instagram, dan Threads, lalu tab TikTok.
 * Isinya hanya data jadwal dari sistem. File video tidak ikut; upload tetap dilakukan di CRM.
 */
class ScheduleSheetService
{
    private const TZ = 'Asia/Jakarta';

    /** Jadwal yang sudah lewat lebih dari ini tidak dimasukkan. */
    private const PAST_DAYS = 30;

    public const HEADER = ['TANGGAL', 'HARI', 'JAM (WIB)', 'JUDUL KONTEN', 'JENIS', 'CAPTION', 'PIC', 'STATUS', 'LINK TAYANG', 'VIEWS'];

    public const META = [SocialPost::FACEBOOK, SocialPost::INSTAGRAM, SocialPost::THREADS];

    private const DAYS = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    private const POST_STATUS = [
        'scheduled' => 'Terjadwal',
        'prepared' => 'Disiapkan',
        'publishing' => 'Sedang diunggah',
        'processing' => 'Diproses platform',
        'waiting_live' => 'Menunggu LIVE',
        'published' => 'Tayang',
        'failed' => 'Gagal',
        'cancelled' => 'Dibatalkan',
    ];

    /**
     * Baris per platform, urut tanggal tayang.
     *
     * @return array<string, list<list<string|int|null>>>
     */
    public function sections(): array
    {
        $since = now()->subDays(self::PAST_DAYS);
        $rows = array_fill_keys([...self::META, SocialPost::TIKTOK], []);
        $names = User::query()->pluck('name', 'id');

        $slots = AiScheduleSlot::query()
            ->where('status', '!=', AiScheduleSlot::REJECTED)
            ->where(fn ($q) => $q->whereNull('scheduled_at')->orWhere('scheduled_at', '>=', $since))
            ->whereHas('plan', fn ($q) => $q->where('status', '!=', 'dibatalkan'))
            ->with(['plan', 'post', 'broadcast'])
            ->get();
        foreach ($slots as $slot) {
            $plan = $slot->plan;
            $target = AiScheduleService::target($slot);
            $format = $slot->format ?? UploadRules::defaultFormat((string) $plan->media_kind, $slot->platform);
            $status = $slot->status === AiScheduleSlot::DRAFT ? 'Menunggu persetujuan' : $this->statusLabel($target, $format);
            $rows[$slot->platform][] = $this->row(
                $target?->scheduled_at ?? $slot->scheduled_at,
                (string) ($plan->title ?? ''),
                $this->jenis((string) $plan->media_kind, $slot->platform, $format),
                (string) ($slot->caption ?? ''),
                (string) ($names[$plan->created_by] ?? ''),
                $status,
                $target?->post_url,
                $slot->views,
            );
        }

        $linkedPosts = $slots->pluck('social_post_id')->filter()->all();
        SocialPost::query()
            ->whereNotIn('id', $linkedPosts)
            ->where('scheduled_at', '>=', $since)
            ->with('item')
            ->get()
            ->each(function (SocialPost $post) use (&$rows, $names): void {
                $rows[$post->platform][] = $this->row(
                    $post->scheduled_at,
                    (string) ($post->item->title ?? ''),
                    in_array($post->platform, [SocialPost::FACEBOOK, SocialPost::INSTAGRAM], true) ? 'Reels' : 'Video',
                    (string) ($post->caption ?? ''),
                    (string) ($post->item->creator_name ?? $names[$post->created_by] ?? ''),
                    $this->statusLabel($post, null),
                    $post->post_url,
                    null,
                );
            });

        SocialBroadcast::query()
            ->whereNull('ai_schedule_slot_id')
            ->where('kind', SocialBroadcast::KIND_CONTENT)
            ->where('scheduled_at', '>=', $since)
            ->get()
            ->each(function (SocialBroadcast $b) use (&$rows, $names): void {
                $rows[$b->platform][] = $this->row(
                    $b->scheduled_at,
                    (string) ($b->title ?? ''),
                    $this->broadcastJenis($b),
                    (string) ($b->caption ?? ''),
                    (string) ($names[$b->created_by] ?? ''),
                    $this->statusLabel($b, $b->format === SocialBroadcast::DRAF ? 'draf' : null),
                    $b->post_url,
                    null,
                );
            });

        foreach ($rows as $platform => $list) {
            usort($list, fn (array $a, array $b): int => strcmp((string) ($a[10] ?? '9'), (string) ($b[10] ?? '9')));
            $rows[$platform] = array_map(fn (array $r): array => array_slice($r, 0, 10), $list);
        }

        return $rows;
    }

    /**
     * Isi dua tab dalam bentuk tabel biasa, dipakai Excel dan Google Sheets.
     *
     * @return array{Meta: list<list<string|int|null>>, TikTok: list<list<string|int|null>>}
     */
    public function tabs(): array
    {
        $sections = $this->sections();
        $meta = [];
        foreach (self::META as $platform) {
            $label = SocialPost::PLATFORM_LABELS[$platform];
            $meta[] = [mb_strtoupper($label).' ('.count($sections[$platform]).' jadwal)'];
            $meta[] = self::HEADER;
            array_push($meta, ...($sections[$platform] !== [] ? $sections[$platform] : [['Belum ada jadwal '.$label.'.']]));
            $meta[] = [];
        }
        $tiktok = [['TIKTOK ('.count($sections[SocialPost::TIKTOK]).' jadwal)'], self::HEADER];
        array_push($tiktok, ...($sections[SocialPost::TIKTOK] !== [] ? $sections[SocialPost::TIKTOK] : [['Belum ada jadwal TikTok.']]));

        return ['Meta' => $meta, 'TikTok' => $tiktok];
    }

    public function excel(): BinaryFileResponse
    {
        $book = new XlsxBook;
        foreach ($this->tabs() as $name => $table) {
            $book->sheet($name, $table, self::HEADER);
        }

        return $book->download('jadwal-konten-meta-tiktok-'.now(self::TZ)->format('Y-m-d').'.xlsx');
    }

    /** @return list<string|int|null> */
    private function row(?CarbonInterface $at, string $title, string $jenis, string $caption, string $pic, string $status, ?string $url, ?int $views): array
    {
        $local = $at?->copy()->timezone(self::TZ);

        return [
            $local?->format('d/m/Y') ?? 'Belum diatur',
            $local !== null ? self::DAYS[$local->dayOfWeek] : '',
            $local?->format('H.i') ?? '',
            $title !== '' ? $title : 'Tanpa judul',
            $jenis,
            Str::limit(trim(preg_replace('/\s+/u', ' ', $caption) ?? ''), 300),
            $pic,
            $status,
            $url ?? '',
            $views,
            $local?->format('YmdHi') ?? '9',
        ];
    }

    private function jenis(string $kind, string $platform, ?string $format): string
    {
        return match ($format) {
            'reels' => 'Reels',
            'story' => $kind === 'video' ? 'Story video' : 'Story foto',
            'draf' => 'Draf TikTok, '.strtolower(UploadRules::KIND_LABELS[$kind] ?? $kind),
            default => UploadRules::KIND_LABELS[$kind] ?? 'Postingan',
        };
    }

    private function broadcastJenis(SocialBroadcast $b): string
    {
        return match ($b->format) {
            SocialBroadcast::STORY => $b->hasVideo() ? 'Story video' : 'Story foto',
            SocialBroadcast::DRAF => 'Draf TikTok',
            SocialBroadcast::CAROUSEL => $b->hasVideo() ? 'Carousel foto dan video' : 'Carousel foto',
            SocialBroadcast::TEKS => 'Teks saja',
            default => 'Foto',
        }.($b->kind !== SocialBroadcast::KIND_CONTENT ? ', pengumuman LIVE' : '');
    }

    private function statusLabel(SocialPost|SocialBroadcast|null $target, ?string $format): string
    {
        if ($target === null) {
            return 'Terjadwal';
        }
        if ($format === 'draf' && $target->status === 'published') {
            return 'Masuk draf TikTok';
        }

        return self::POST_STATUS[$target->status] ?? $target->status;
    }
}
