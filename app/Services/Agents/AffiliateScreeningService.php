<?php

namespace App\Services\Agents;

use App\Enums\UserRole;
use App\Models\AffiliateScreening;
use App\Models\AffiliateSubmission;
use App\Models\CrmSetting;
use App\Models\TikTokAffiliateOrder;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\AiInsightService;
use App\Services\Assistant\GeminiAssistant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Penyaring pendaftar affiliate. Gemini membaca angka dari screenshot profil TikTok dan
 * Pusat Kreator TikTok Shop, lalu persen dihitung dengan rumus tetap di bawah, bukan oleh AI.
 * Angka yang tidak terbaca ditulis belum tersedia, bukan nol. Tim yang menerima atau menolak.
 * Yang dikirim ke AI hanya screenshot dan username, tanpa nama, WhatsApp, atau data pembeli.
 */
class AffiliateScreeningService
{
    public const MIN_FOLLOWERS = 1000;

    public const MIN_ITEMS_SOLD = 1;

    /** Bobot nilai dalam persen. */
    public const WEIGHTS = [
        'penjualan' => 35,
        'followers' => 25,
        'kecocokan' => 20,
        'keaktifan' => 10,
        'keaslian' => 10,
    ];

    public const PRIORITY_AT = 75;

    public const REVIEW_AT = 50;

    /** Di bawah ini datanya terlalu sedikit untuk dinilai, jadi selalu dicek tim. */
    public const MIN_COVERAGE = 60;

    private const MIMES = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'gif' => 'image/gif', 'heic' => 'image/heic', 'heif' => 'image/heif',
    ];

    public function __construct(
        private readonly GeminiAssistant $gemini,
        private readonly AiInsightService $ai,
        private readonly ActivityService $activity,
    ) {}

    /** Nilai satu pendaftar. Penilaian lama ditimpa, keputusan tim tetap disimpan. */
    public function screen(AffiliateSubmission $submission): AffiliateScreening
    {
        $read = $this->readScreenshots($submission);
        $engine = $read === null ? 'rules' : 'gemini';
        $read ??= [];

        // Angka dari verifikasi API TikTok Shop lebih dipercaya daripada screenshot.
        $verified = $submission->tiktok_verify_status === 'verified';
        $followers = $verified && $submission->tiktok_followers !== null ? (int) $submission->tiktok_followers : $this->int($read['followers'] ?? null);
        $itemsSold = $this->int($read['terjual_30_hari'] ?? null);
        $gmv = $verified && $submission->tiktok_creator_gmv !== null ? (int) $submission->tiktok_creator_gmv : $this->int($read['gmv_30_hari'] ?? null);
        $videos = $this->int($read['video_30_hari'] ?? null);
        $nicheFit = $this->pct($read['kecocokan'] ?? null);
        $authenticity = $this->pct($read['keaslian'] ?? null);
        $usernameRead = trim((string) ($read['username'] ?? ''));
        $usernameMatch = $usernameRead === '' ? null : $this->handle($usernameRead) === $this->handle((string) $submission->tiktok_username);

        $scores = [
            'penjualan' => $itemsSold === null ? null : $this->band($itemsSold, [[0, 0], [1, 40], [5, 60], [20, 80], [50, 100]]),
            'followers' => $followers === null ? null : $this->band($followers, [[0, 0], [1000, 50], [5000, 70], [10000, 85], [50000, 100]]),
            'kecocokan' => $nicheFit,
            'keaktifan' => $videos === null ? null : $this->band($videos, [[0, 0], [1, 40], [4, 70], [10, 100]]),
            'keaslian' => $this->authenticityScore($usernameMatch, $authenticity, $read),
        ];

        $coveredWeight = 0;
        $sum = 0.0;
        foreach (self::WEIGHTS as $key => $weight) {
            if ($scores[$key] !== null) {
                $coveredWeight += $weight;
                $sum += $scores[$key] * $weight;
            }
        }
        $total = $coveredWeight > 0 ? (int) round($sum / $coveredWeight) : null;

        $reasons = [];
        $hardFail = false;
        if ($followers !== null && $followers < self::MIN_FOLLOWERS) {
            $hardFail = true;
            $reasons[] = 'Followers '.number_format($followers, 0, ',', '.').' di bawah syarat minimal '.number_format(self::MIN_FOLLOWERS, 0, ',', '.').'.';
        }
        if ($itemsSold !== null && $itemsSold < self::MIN_ITEMS_SOLD) {
            $hardFail = true;
            $reasons[] = 'Belum ada penjualan TikTok Shop dalam 30 hari terakhir.';
        }
        if ($usernameMatch === false) {
            $hardFail = true;
            $reasons[] = 'Username di screenshot (@'.$this->handle($usernameRead).') berbeda dengan isian formulir (@'.$this->handle((string) $submission->tiktok_username).').';
        }
        if ($followers === null) {
            $reasons[] = 'Jumlah followers belum tersedia: tidak terbaca dari screenshot.';
        }
        if ($itemsSold === null) {
            $reasons[] = 'Penjualan TikTok Shop belum tersedia: minta screenshot Pusat Kreator TikTok Shop.';
        }
        if ($read === [] && $engine === 'rules') {
            $reasons[] = $this->shots($submission)->isEmpty() ? 'Pendaftar belum mengunggah screenshot.' : 'AI belum aktif, screenshot perlu dicek manual.';
        }

        $verdict = match (true) {
            $hardFail => AffiliateScreening::UNQUALIFIED,
            $coveredWeight < self::MIN_COVERAGE || $total === null => AffiliateScreening::REVIEW,
            $total >= self::PRIORITY_AT => AffiliateScreening::PRIORITY,
            $total >= self::REVIEW_AT => AffiliateScreening::REVIEW,
            default => AffiliateScreening::NOT_YET,
        };

        $screening = AffiliateScreening::query()->updateOrCreate(
            ['affiliate_submission_id' => $submission->id],
            [
                'followers' => $followers,
                'items_sold_30d' => $itemsSold,
                'gmv_30d' => $gmv,
                'videos_30d' => $videos,
                'username_read' => $usernameRead !== '' ? mb_substr($this->handle($usernameRead), 0, 60) : null,
                'username_match' => $usernameMatch,
                'niche_fit' => $nicheFit,
                'authenticity' => $authenticity,
                'scores' => $scores,
                'total_percent' => $total,
                'coverage_percent' => $coveredWeight,
                'verdict' => $verdict,
                'reasons' => $reasons,
                'ai_summary' => isset($read['ringkasan']) ? mb_substr(trim((string) $read['ringkasan']), 0, 600) : null,
                'ai_engine' => $engine,
                'screened_at' => now(),
            ],
        );

        $this->notify($screening->refresh(), $submission);

        return $screening;
    }

    /**
     * Nilai pendaftar baru yang belum dinilai. Dipanggil scheduler tiap 10 menit.
     */
    public function screenPending(int $limit = 10): int
    {
        $subs = AffiliateSubmission::query()
            ->whereNotIn('id', AffiliateScreening::query()->select('affiliate_submission_id'))
            ->where('created_at', '>=', now()->subDays(30))
            ->latest('id')
            ->limit($limit)
            ->get();

        $done = 0;
        foreach ($subs as $sub) {
            try {
                $this->screen($sub);
                $done++;
            } catch (Throwable) {
                // Dicoba lagi pada putaran berikutnya.
            }
        }

        return $done;
    }

    /**
     * Baca screenshot dengan Gemini. Null bila AI belum aktif atau tidak ada screenshot.
     *
     * @return array<string, mixed>|null
     */
    private function readScreenshots(AffiliateSubmission $submission): ?array
    {
        $shots = $this->shots($submission);
        if ($shots->isEmpty() || ! $this->gemini->isConfigured() || $this->gemini->provider() !== 'gemini') {
            return null;
        }

        $parts = [];
        foreach ($shots->take(5) as $shot) {
            $path = (string) ($shot['path'] ?? '');
            if ($path === '' || ! Storage::disk('local')->exists($path)) {
                continue;
            }
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $parts[] = ['inlineData' => ['mimeType' => self::MIMES[$ext] ?? 'image/jpeg', 'data' => base64_encode((string) Storage::disk('local')->get($path))]];
        }
        if ($parts === []) {
            return null;
        }

        $num = ['type' => 'INTEGER', 'nullable' => true];
        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'username' => ['type' => 'STRING', 'nullable' => true],
                'followers' => $num,
                'terjual_30_hari' => $num,
                'gmv_30_hari' => $num,
                'video_30_hari' => $num,
                'kecocokan' => $num,
                'keaslian' => $num,
                'jenis_screenshot' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                'ringkasan' => ['type' => 'STRING'],
            ],
            'required' => ['ringkasan'],
        ];

        $system = 'Kamu pemeriksa pendaftaran affiliate Junso, brand perawatan wajah pria Indonesia. '
            .'Baca angka dari screenshot apa adanya. Bila angka tidak terlihat jelas, isi null, jangan menebak dan jangan isi 0. '
            .'Angka seperti 12,3K berarti 12300. Jangan menilai fisik atau pribadi orangnya.';
        $prompt = 'Username di formulir: @'.$this->handle((string) $submission->tiktok_username).".\n"
            ."Dari screenshot profil TikTok dan Pusat Kreator TikTok Shop, isi:\n"
            ."- username: username yang terlihat di screenshot, tanpa @.\n"
            ."- followers: jumlah followers.\n"
            ."- terjual_30_hari: jumlah produk terjual 30 hari terakhir di Pusat Kreator TikTok Shop.\n"
            ."- gmv_30_hari: GMV 30 hari dalam rupiah.\n"
            ."- video_30_hari: jumlah video yang diunggah 30 hari terakhir bila terlihat.\n"
            ."- kecocokan: 0 sampai 100, seberapa cocok isi kontennya dengan perawatan wajah atau gaya hidup pria.\n"
            ."- keaslian: 0 sampai 100, 100 bila screenshot terlihat asli tanpa tanda suntingan dan angkanya konsisten.\n"
            ."- jenis_screenshot: daftar jenis yang ada, misalnya profil atau pusat_kreator.\n"
            .'- ringkasan: dua kalimat bahasa Indonesia untuk tim.';

        try {
            return $this->gemini->structured($system, $prompt, $schema, 'agent.affiliate_screen', 1024, null, null, $parts)['data'];
        } catch (RuntimeException) {
            return null;
        }
    }

    /** @return Collection<int, array<string, mixed>> */
    private function shots(AffiliateSubmission $submission): Collection
    {
        return collect(is_array($submission->tiktok_screenshots) ? $submission->tiktok_screenshots : []);
    }

    /** @param  array<string, mixed>  $read */
    private function authenticityScore(?bool $usernameMatch, ?int $authenticity, array $read): ?int
    {
        $parts = [];
        if ($usernameMatch !== null) {
            $parts[] = $usernameMatch ? 100 : 0;
        }
        if ($authenticity !== null) {
            $parts[] = $authenticity;
        }
        $types = array_map('strtolower', array_map('strval', (array) ($read['jenis_screenshot'] ?? [])));
        if ($types !== []) {
            $hasProfile = collect($types)->contains(fn (string $t): bool => str_contains($t, 'profil'));
            $hasCreator = collect($types)->contains(fn (string $t): bool => str_contains($t, 'kreator') || str_contains($t, 'creator'));
            $parts[] = ($hasProfile ? 50 : 0) + ($hasCreator ? 50 : 0);
        }

        return $parts === [] ? null : (int) round(array_sum($parts) / count($parts));
    }

    /** @param  list<array{0: int, 1: int}>  $bands */
    private function band(int $value, array $bands): int
    {
        $score = 0;
        foreach ($bands as [$from, $points]) {
            if ($value >= $from) {
                $score = $points;
            }
        }

        return $score;
    }

    private function int(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v >= 0 ? (int) $v : null;
    }

    private function pct(mixed $v): ?int
    {
        return is_numeric($v) ? max(0, min(100, (int) $v)) : null;
    }

    private function handle(string $raw): string
    {
        return strtolower(ltrim(trim($raw), '@'));
    }

    /** Lonceng ke Fikri, Elisya, dan Neneng untuk pendaftar Prioritas, sekali saja. */
    private function notify(AffiliateScreening $screening, AffiliateSubmission $submission): void
    {
        if ($screening->verdict !== AffiliateScreening::PRIORITY || $screening->notified_at !== null || $screening->decision !== null) {
            return;
        }

        $message = sprintf(
            'Pendaftar affiliate Prioritas: @%s, nilai %d%%, followers %s, terjual 30 hari %s. Cek lalu putuskan Terima atau Tolak.',
            $this->handle((string) $submission->tiktok_username),
            (int) $screening->total_percent,
            $screening->followers !== null ? number_format($screening->followers, 0, ',', '.') : 'belum tersedia',
            $screening->items_sold_30d !== null ? number_format($screening->items_sold_30d, 0, ',', '.') : 'belum tersedia',
        );
        foreach ($this->recipients() as $user) {
            $this->activity->record(null, 'Affiliate', $message, null, '/agen/operasional', $user, null, 'affiliate.screen.priority');
        }
        $screening->forceFill(['notified_at' => now()])->save();
    }

    /** @return Collection<int, User> */
    public function recipients(): Collection
    {
        $ids = json_decode((string) CrmSetting::get('affiliate_screen_user_ids', '[]'), true);
        if (is_array($ids) && $ids !== []) {
            return User::query()->whereIn('id', array_map('intval', $ids))->where('is_active', true)->get();
        }

        return User::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('name', 'like', '%fikri%')->orWhere('name', 'like', '%elisya%')->orWhere('name', 'like', '%neneng%'))
            ->get();
    }

    public function canDecide(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return in_array($user->userRole(), [UserRole::Owner, UserRole::Administrator], true)
            || $this->recipients()->contains('id', $user->id);
    }

    /** Keputusan tim. Diterima membuat status affiliate menjadi Aktif bila masih Baru Masuk. */
    public function decide(AffiliateScreening $screening, string $decision, User $user): void
    {
        if (! in_array($decision, ['diterima', 'ditolak'], true)) {
            throw new RuntimeException('Keputusan tidak dikenal.');
        }
        if ($screening->decision !== null) {
            throw new RuntimeException('Pendaftar ini sudah diputuskan '.$screening->decision.'.');
        }

        $screening->forceFill(['decision' => $decision, 'decided_by' => $user->id, 'decided_at' => now()])->save();

        $submission = $screening->submission;
        if ($decision === 'diterima' && $submission !== null && $submission->status === 'baru') {
            $submission->forceFill(['status' => 'aktif', 'updated_by' => $user->id])->save();
        }
    }

    /**
     * Draf pesan WhatsApp untuk tim. Tidak pernah dikirim otomatis; tim yang membuka WhatsApp.
     *
     * @return array{text: string, url: string|null, engine: string}
     */
    public function draftMessage(AffiliateScreening $screening): array
    {
        $accepted = $screening->decision !== 'ditolak';
        $fallback = $accepted
            ? 'Halo Kak, terima kasih sudah mendaftar JUNSO Affiliate Program. Akun Kakak lolos seleksi awal. Kami kirimkan bahan konten dan info komisi ya. Boleh dibalas OK bila siap mulai.'
            : 'Halo Kak, terima kasih sudah mendaftar JUNSO Affiliate Program. Untuk saat ini akun Kakak belum memenuhi syarat followers minimal 1.000 dan penjualan TikTok Shop. Silakan daftar lagi setelah syarat terpenuhi ya.';

        $text = $fallback;
        $engine = 'template';
        try {
            $raw = $this->ai->promptJson(
                'Tulis ulang pesan WhatsApp singkat, ramah, dan sopan dari tim JUNSO untuk kreator affiliate. Jangan menjanjikan komisi tertentu atau hasil penjualan. '
                .'Maksimal 400 karakter. Pesan dasar: '.$fallback.' Balas JSON {"pesan": "..."}',
                'agent.affiliate_message',
            );
            if (is_array($raw) && trim((string) ($raw['pesan'] ?? '')) !== '') {
                $text = mb_substr(trim((string) $raw['pesan']), 0, 500);
                $engine = 'gemini';
            }
        } catch (Throwable) {
            // Templat tetap dipakai.
        }

        $digits = (string) ($screening->submission?->whatsapp_normalized ?? '');

        return [
            'text' => $text,
            'url' => strlen($digits) >= 9 ? 'https://wa.me/'.$digits.'?text='.rawurlencode($text) : null,
            'engine' => $engine,
        ];
    }

    /**
     * Penjualan nyata lewat affiliate ini sejak diterima, untuk dibandingkan dengan nilai awal.
     *
     * @return array{orders: int, items: int}|null
     */
    public function salesSinceDecision(AffiliateScreening $screening): ?array
    {
        if ($screening->decision !== 'diterima' || $screening->decided_at === null) {
            return null;
        }

        $rows = TikTokAffiliateOrder::query()
            ->where('affiliate_submission_id', $screening->affiliate_submission_id)
            ->where('ordered_at', '>=', $screening->decided_at)
            ->get(['order_status', 'quantity', 'external_order_id']);
        $valid = $rows->reject(fn (TikTokAffiliateOrder $o): bool => $o->isCancelled());

        return ['orders' => $valid->pluck('external_order_id')->unique()->count(), 'items' => (int) $valid->sum('quantity')];
    }
}
