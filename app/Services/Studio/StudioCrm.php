<?php

namespace App\Services\Studio;

use App\Models\AiMarketingJob;
use App\Models\AiProductFact;
use App\Models\MasterSku;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Agents\AiScheduleService;
use App\Services\AiMarketing\AiMarketingAccess;
use App\Services\Editor\EditorHandoffService;
use App\Services\Social\UploadPageService;
use App\Services\Social\UploadRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Data CRM untuk Studio Editor AI, dibaca langsung dari database tanpa lewat internet.
 * Sengaja hemat: produk tanpa HPP, tanpa data pelanggan, dan skrip hanya yang sudah lolos audit.
 */
class StudioCrm
{
    public function __construct(private EditorHandoffService $handoff, private AiScheduleService $schedule) {}

    /**
     * Daftar produk ringkas untuk panel Produk CRM.
     *
     * @return array<string, mixed>
     */
    public function products(string $search, int $page = 1): array
    {
        $search = mb_substr(trim($search), 0, 60);
        $query = MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('product_name', 'like', $like));
            })
            ->orderByRaw('image_url is null')
            ->orderBy('name');

        $result = $query->paginate(24, ['id', 'sku', 'name', 'product_name', 'variant_name', 'category_name', 'image_url', 'price', 'stock_on_hand'], 'page', max(1, min(100, $page)));
        $factIds = AiProductFact::query()->whereIn('master_sku_id', $result->pluck('id'))->pluck('master_sku_id')->all();

        return [
            'ok' => true,
            'data' => $result->getCollection()->map(fn (MasterSku $p): array => [
                'id' => (int) $p->id,
                'sku' => (string) $p->sku,
                'name' => (string) $p->name,
                'variant' => $p->variant_name,
                'category' => $p->category_name,
                'image_url' => $p->image_url ?: null,
                'price' => (int) $p->price,
                'in_stock' => (int) $p->stock_on_hand > 0,
                'has_facts' => in_array($p->id, $factIds, true),
            ])->values()->all(),
            'page' => $result->currentPage(),
            'last_page' => $result->lastPage(),
        ];
    }

    /**
     * Satu produk beserta Fakta Produk AI-nya: BPOM, bahan, klaim resmi dan klaim terlarang.
     *
     * @return array<string, mixed>
     */
    public function product(int $id): array
    {
        $p = MasterSku::query()->where('is_active', true)->find($id);
        if ($p === null) {
            throw new HttpException(404, 'Produk tidak ditemukan atau tidak aktif.');
        }
        $fact = AiProductFact::query()->where('master_sku_id', $p->id)->first();

        return [
            'ok' => true,
            'data' => [
                'id' => (int) $p->id,
                'sku' => (string) $p->sku,
                'name' => (string) $p->name,
                'variant' => $p->variant_name,
                'category' => $p->category_name,
                'image_url' => $p->image_url ?: null,
                'price' => (int) $p->price,
                'facts' => $fact === null ? null : [
                    'bpom' => $fact->bpom_number,
                    'ingredients' => $fact->ingredients,
                    'claims' => array_column($fact->officialClaims(), 'claim'),
                    'forbidden' => $fact->forbiddenClaims(),
                    'complete' => $fact->isComplete(),
                ],
            ],
        ];
    }

    /**
     * Skrip Tim AI Marketing yang siap diproduksi: sudah lolos dan terkirim.
     *
     * @return array<int, array<string, mixed>>
     */
    public function jobs(User $user): array
    {
        $jobs = AiMarketingAccess::scopeVisible(AiMarketingJob::query(), $user)
            ->where('status', AiMarketingJob::SENT)
            ->with('product:id,name')
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return $jobs->map(function (AiMarketingJob $job): array {
            $scripts = $this->scripts($job);

            return [
                'id' => (int) $job->id,
                'mode' => $job->isVideoMode() ? 'video' : 'ide',
                'product' => $job->product?->name,
                'finished_at' => $job->finished_at?->toIso8601String(),
                'konten' => array_map(fn (array $k, int $i): array => [
                    'index' => $i,
                    'judul' => (string) ($k['judul'] ?? ''),
                    'platform' => (string) ($k['platform'] ?? ''),
                    'durasi_detik' => (int) ($k['durasi_detik'] ?? 0),
                ], $scripts, array_keys($scripts)),
                'produksi' => (object) (array) (($job->flags ?? [])['produksi'] ?? []),
            ];
        })->values()->all();
    }

    /**
     * Skrip lengkap satu pekerjaan, untuk disusun jadi timeline tanpa memanggil AI lagi.
     *
     * @return array<string, mixed>
     */
    public function job(User $user, int $id): array
    {
        $model = $this->viewable($user, $id);
        $product = $model->product;

        return [
            'id' => (int) $model->id,
            'mode' => $model->isVideoMode() ? 'video' : 'ide',
            'has_video' => $this->videoPath($model) !== null,
            'video_name' => $model->video_name,
            'product' => $product === null ? null : [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'image_url' => $product->image_url ?: null,
            ],
            'konten' => $this->scripts($model),
            'produksi' => (object) (array) (($model->flags ?? [])['produksi'] ?? []),
        ];
    }

    /** Pekerjaan yang boleh dilihat akun ini dan sudah lolos audit. Selain itu 404. */
    public function viewable(User $user, int $id): AiMarketingJob
    {
        $job = AiMarketingJob::query()->with('product:id,name,image_url')->find($id);
        if ($job === null || ! AiMarketingAccess::canView($user, $job) || $job->status !== AiMarketingJob::SENT) {
            throw new HttpException(404, 'Skrip tidak ditemukan atau belum lolos audit.');
        }

        return $job;
    }

    /** Jalur file video mentah yang dianalisis Tim AI Marketing, bila ada. */
    public function videoPath(AiMarketingJob $job): ?string
    {
        $path = (string) $job->video_path;
        if (! $job->isVideoMode() || $path === '' || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return $path;
    }

    /** Tandai satu konten sedang diedit beserta alamat proyeknya, supaya tampil di AI Marketing. */
    public function markEditing(User $user, AiMarketingJob $job, int $konten, string $projectUrl): void
    {
        if (! array_key_exists($konten, $this->scripts($job))) {
            return;
        }
        $current = (array) ((($job->flags ?? [])['produksi'] ?? [])[(string) $konten] ?? []);
        if (($current['status'] ?? null) !== 'dikirim' || ($current['project_url'] ?? null) !== $projectUrl) {
            EditorHandoffService::markProduction($job, $konten, ['status' => 'diedit', 'project_url' => $projectUrl], $user);
        }
    }

    /**
     * Simpan satu potongan video jadi secara berurutan, sama seperti Upload Konten, supaya lolos batas unggah server.
     *
     * @param  array{upload_id: string, index: int, total: int, size: int}  $data
     * @return array<string, mixed>
     */
    public function storeChunk(User $user, array $data, UploadedFile $chunk): array
    {
        if ((int) $data['size'] > UploadRules::VIDEO_MAX_MB * 1024 * 1024) {
            throw new HttpException(422, 'Video terlalu besar untuk Upload Konten.');
        }

        $key = "editor_chunk:{$user->id}:{$data['upload_id']}";
        $part = "upload-tmp/{$user->id}/editor-{$data['upload_id']}.part";
        $doneKey = "editor_chunk_done:{$user->id}:{$data['upload_id']}";
        $index = (int) $data['index'];
        $last = (int) $data['total'] - 1;

        // Potongan terakhir dikirim ulang karena jawaban sebelumnya tidak sampai: pakai hasil yang sudah jadi.
        $finished = Cache::get($doneKey);
        if (is_string($finished) && $index === $last) {
            return ['ok' => true, 'done' => true, 'path' => $finished];
        }

        $disk = Storage::disk('local');
        $bytes = (string) file_get_contents($chunk->getRealPath());
        $expected = (int) Cache::get($key, 0);

        // Potongan yang sama dikirim ulang setelah internet putus: file dipotong ke awal potongan itu lalu ditulis ulang.
        if ($index === $expected - 1 && $index < $last && $disk->exists($part)) {
            $handle = fopen($disk->path($part), 'r+b');
            if ($handle === false) {
                throw new HttpException(409, 'File sementara tidak ditemukan. Kirim ulang.');
            }
            ftruncate($handle, $index * strlen($bytes));
            fseek($handle, 0, SEEK_END);
            fwrite($handle, $bytes);
            fclose($handle);
            Cache::put($key, $expected, now()->addHours(3));

            return ['ok' => true, 'done' => false];
        }
        if ($index !== $expected) {
            throw new HttpException(409, 'Urutan unggahan terputus. Kirim ulang.');
        }

        if ($expected === 0) {
            $disk->put($part, $bytes);
        } else {
            file_put_contents($disk->path($part), $bytes, FILE_APPEND);
        }
        clearstatcache();
        $size = (int) filesize($disk->path($part));
        if ($size > (int) $data['size']) {
            $disk->delete($part);
            Cache::forget($key);
            throw new HttpException(422, 'Ukuran file tidak cocok. Kirim ulang.');
        }
        if ((int) $data['index'] < (int) $data['total'] - 1) {
            Cache::put($key, $expected + 1, now()->addHours(3));

            return ['ok' => true, 'done' => false];
        }

        Cache::forget($key);
        $head = (string) file_get_contents($disk->path($part), false, null, 0, 12);
        if ($size !== (int) $data['size'] || substr($head, 4, 4) !== 'ftyp') {
            $disk->delete($part);
            throw new HttpException(422, 'Isi file tidak dikenali sebagai video MP4.');
        }
        $final = "social-uploads/{$user->id}/".now()->format('Ym').'/'.Str::random(32).'.mp4';
        $disk->move($part, $final);
        Cache::put($doneKey, $final, now()->addMinutes(30));

        return ['ok' => true, 'done' => true, 'path' => $final];
    }

    /**
     * Video jadi masuk Upload Konten sebagai draf, lengkap dengan jadwal tayang per platform.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function send(User $user, array $data): array
    {
        $job = null;
        if (! empty($data['job_id'])) {
            $candidate = AiMarketingJob::query()->find($data['job_id']);
            $job = $candidate !== null && AiMarketingAccess::canView($user, $candidate) ? $candidate : null;
        }

        $plan = $this->handoff->send($user, (string) $data['path'], [
            'name' => (string) ($data['name'] ?? 'video-studio-editor.mp4'),
            'duration' => isset($data['duration']) ? (float) $data['duration'] : null,
            'width' => isset($data['width']) ? (int) $data['width'] : null,
            'height' => isset($data['height']) ? (int) $data['height'] : null,
        ], (string) ($data['title'] ?? ''), (string) ($data['caption'] ?? ''), (array) $data['platforms'], $job, isset($data['konten']) ? (int) $data['konten'] : null, (array) ($data['times'] ?? []));

        return [
            'ok' => true,
            'plan_id' => (int) $plan->id,
            'platforms' => $plan->slots->count(),
            'url' => rtrim((string) config('app.url'), '/').'/tasks?mode=upload',
            // Jadwal tayang per platform yang masuk ke dasbor, dalam WIB.
            'jadwal' => $plan->slots->map(fn ($slot): array => [
                'platform' => SocialPost::PLATFORM_LABELS[$slot->platform] ?? $slot->platform,
                'at' => $slot->scheduled_at?->timezone(EditorHandoffService::TZ)->translatedFormat('l, d F Y H.i'),
                'reason' => $slot->reason,
            ])->values()->all(),
        ];
    }

    /**
     * Usulan jam tayang per platform dari data views Junso, tanpa AI.
     *
     * @param  array<int, string>  $platforms
     * @return array<string, mixed>
     */
    public function bestTimes(User $user, string $date, array $platforms): array
    {
        if (! UploadPageService::canUpload($user)) {
            throw new HttpException(403, 'Akun ini belum boleh menjadwalkan Upload Konten.');
        }
        $out = [];
        foreach ($this->schedule->proposeTimes(null, $platforms, $date) as $p => $s) {
            $out[$p] = ['date' => $s['at']?->toDateString(), 'time' => $s['at']?->format('H:i'), 'reason' => $s['reason']];
        }

        return ['ok' => true, 'times' => $out];
    }

    /**
     * Skrip terakhir dari Nara, hanya kolom yang dibutuhkan editor.
     *
     * @return array<int, array<string, mixed>>
     */
    public function scripts(AiMarketingJob $job): array
    {
        $key = (int) $job->id;
        if (! array_key_exists($key, $this->memo)) {
            $out = (array) ($job->latestStep('nara')?->output['konten'] ?? []);
            $this->memo[$key] = array_values(array_map(fn ($k): array => [
                'judul' => (string) ($k['judul'] ?? ''),
                'platform' => (string) ($k['platform'] ?? ''),
                'durasi_detik' => (int) ($k['durasi_detik'] ?? 30),
                'hook' => (string) ($k['hook'] ?? ''),
                'adegan' => array_values(array_map(fn ($s): array => [
                    'waktu' => (string) ($s['waktu'] ?? ''),
                    'visual' => (string) ($s['visual'] ?? ''),
                    'naskah' => (string) ($s['naskah'] ?? ''),
                    'teks_layar' => (string) ($s['teks_layar'] ?? ''),
                ], array_filter((array) ($k['adegan'] ?? []), 'is_array'))),
                'cta' => (string) ($k['cta'] ?? ''),
                'caption' => (string) ($k['caption'] ?? ''),
                'hashtag' => array_values(array_map('strval', (array) ($k['hashtag'] ?? []))),
            ], array_filter($out, 'is_array')));
        }

        return $this->memo[$key];
    }

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $memo = [];
}
