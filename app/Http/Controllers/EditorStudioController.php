<?php

namespace App\Http\Controllers;

use App\Models\AiMarketingJob;
use App\Models\EditorAccessToken;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\AiMarketing\AiMarketingAccess;
use App\Services\Editor\EditorHandoffService;
use App\Services\Social\UploadRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Alur gabungan Tim AI Marketing dan Studio Editor AI.
 * Editor membaca skrip yang sudah lolos audit Ari, mengambil video mentahnya,
 * lalu mengirim video jadi ke Upload Konten sebagai draf. Semua memakai token akses editor per akun.
 */
class EditorStudioController extends Controller
{
    /** Skrip Tim AI Marketing yang siap diproduksi: sudah lolos dan terkirim. */
    public function jobs(Request $request): JsonResponse
    {
        $user = $this->user($request);

        $jobs = AiMarketingAccess::scopeVisible(AiMarketingJob::query(), $user)
            ->where('status', AiMarketingJob::SENT)
            ->with('product:id,name')
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return response()->json([
            'ok' => true,
            'data' => $jobs->map(fn (AiMarketingJob $job): array => [
                'id' => (int) $job->id,
                'mode' => $job->isVideoMode() ? 'video' : 'ide',
                'product' => $job->product?->name,
                'finished_at' => $job->finished_at?->toIso8601String(),
                'konten' => array_map(fn (array $k, int $i): array => [
                    'index' => $i,
                    'judul' => (string) ($k['judul'] ?? ''),
                    'platform' => (string) ($k['platform'] ?? ''),
                    'durasi_detik' => (int) ($k['durasi_detik'] ?? 0),
                ], $this->scripts($job), array_keys($this->scripts($job))),
                'produksi' => (object) (array) (($job->flags ?? [])['produksi'] ?? []),
            ])->values(),
        ]);
    }

    /** Skrip lengkap satu pekerjaan, untuk disusun jadi timeline tanpa memanggil AI lagi. */
    public function job(Request $request, int $job): JsonResponse
    {
        $user = $this->user($request);
        $model = $this->viewable($user, $job);
        $product = $model->product;

        return response()->json([
            'ok' => true,
            'data' => [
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
            ],
        ]);
    }

    /** Video mentah yang dianalisis Tim AI Marketing, supaya bisa langsung dipotong di editor. */
    public function video(Request $request, int $job): BinaryFileResponse
    {
        $user = $this->user($request);
        $path = $this->videoPath($this->viewable($user, $job));
        abort_if($path === null, 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => 'video/mp4',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Editor memberi tahu bahwa satu konten sedang diedit, beserta alamat proyeknya. */
    public function status(Request $request, int $job): JsonResponse
    {
        $user = $this->user($request);
        $model = $this->viewable($user, $job);
        $data = $request->validate([
            'konten' => ['required', 'integer', 'min:0', 'max:20'],
            'project_url' => ['required', 'string', 'max:300'],
        ]);
        if (! str_starts_with($data['project_url'], config('services.editor.url').'/proyek/')) {
            return response()->json(['ok' => false, 'message' => 'Alamat proyek tidak dikenal.'], 422);
        }
        if (! array_key_exists($data['konten'], $this->scripts($model))) {
            return response()->json(['ok' => false, 'message' => 'Konten tidak ditemukan.'], 404);
        }

        $current = (array) ((($model->flags ?? [])['produksi'] ?? [])[(string) $data['konten']] ?? []);
        if (($current['status'] ?? null) !== 'dikirim' || ($current['project_url'] ?? null) !== $data['project_url']) {
            EditorHandoffService::markProduction($model, (int) $data['konten'], ['status' => 'diedit', 'project_url' => $data['project_url']], $user);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Unggah video jadi per potongan berurutan, sama seperti Upload Konten, supaya lolos batas unggah server.
     */
    public function chunk(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9]{16,40}$/'],
            'index' => ['required', 'integer', 'min:0', 'max:999'],
            'total' => ['required', 'integer', 'min:1', 'max:1000'],
            'size' => ['required', 'integer', 'min:1', 'max:'.(UploadRules::VIDEO_MAX_MB * 1024 * 1024)],
            'chunk' => ['required', 'file', 'max:4096'],
        ]);

        $key = "editor_chunk:{$user->id}:{$data['upload_id']}";
        $part = "upload-tmp/{$user->id}/editor-{$data['upload_id']}.part";
        $expected = (int) Cache::get($key, 0);
        if ((int) $data['index'] !== $expected) {
            return response()->json(['ok' => false, 'message' => 'Urutan unggahan terputus. Kirim ulang.'], 409);
        }

        $disk = Storage::disk('local');
        $bytes = (string) file_get_contents($request->file('chunk')->getRealPath());
        if ($expected === 0) {
            $disk->put($part, $bytes);
        } else {
            file_put_contents($disk->path($part), $bytes, FILE_APPEND);
        }
        clearstatcache();
        $size = (int) filesize($disk->path($part));
        if ($size > $data['size']) {
            $disk->delete($part);
            Cache::forget($key);

            return response()->json(['ok' => false, 'message' => 'Ukuran file tidak cocok. Kirim ulang.'], 422);
        }
        if ((int) $data['index'] < (int) $data['total'] - 1) {
            Cache::put($key, $expected + 1, now()->addHours(3));

            return response()->json(['ok' => true, 'done' => false]);
        }

        Cache::forget($key);
        $head = (string) file_get_contents($disk->path($part), false, null, 0, 12);
        if ($size !== (int) $data['size'] || substr($head, 4, 4) !== 'ftyp') {
            $disk->delete($part);

            return response()->json(['ok' => false, 'message' => 'Isi file tidak dikenali sebagai video MP4.'], 422);
        }
        $final = "social-uploads/{$user->id}/".now()->format('Ym').'/'.Str::random(32).'.mp4';
        $disk->move($part, $final);

        return response()->json(['ok' => true, 'done' => true, 'path' => $final]);
    }

    /** Video jadi masuk Upload Konten sebagai draf untuk platform yang dipilih. */
    public function send(Request $request, EditorHandoffService $handoff): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'path' => ['required', 'string', 'max:200'],
            'title' => ['nullable', 'string', 'max:200'],
            'caption' => ['nullable', 'string', 'max:5000'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(SocialPost::PLATFORMS)],
            'name' => ['nullable', 'string', 'max:191'],
            'duration' => ['nullable', 'numeric', 'min:0', 'max:86400'],
            'width' => ['nullable', 'integer', 'min:0', 'max:20000'],
            'height' => ['nullable', 'integer', 'min:0', 'max:20000'],
            'job_id' => ['nullable', 'integer'],
            'konten' => ['nullable', 'integer', 'min:0', 'max:20'],
        ]);

        $job = null;
        if (! empty($data['job_id'])) {
            $candidate = AiMarketingJob::query()->find($data['job_id']);
            $job = $candidate !== null && AiMarketingAccess::canView($user, $candidate) ? $candidate : null;
        }

        try {
            $plan = $handoff->send($user, $data['path'], [
                'name' => (string) ($data['name'] ?? 'video-studio-editor.mp4'),
                'duration' => isset($data['duration']) ? (float) $data['duration'] : null,
                'width' => isset($data['width']) ? (int) $data['width'] : null,
                'height' => isset($data['height']) ? (int) $data['height'] : null,
            ], (string) ($data['title'] ?? ''), (string) ($data['caption'] ?? ''), $data['platforms'], $job, isset($data['konten']) ? (int) $data['konten'] : null);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'plan_id' => (int) $plan->id,
            'platforms' => $plan->slots->count(),
            'url' => rtrim((string) config('app.url'), '/').'/tasks?mode=upload',
        ]);
    }

    private function user(Request $request): User
    {
        $token = EditorAccessToken::resolve($request->bearerToken());
        abort_if($token === null, 401, 'Sesi editor habis. Buka lagi dari CRM.');

        return $token->user;
    }

    private function viewable(User $user, int $id): AiMarketingJob
    {
        $job = AiMarketingJob::query()->with('product:id,name,image_url')->find($id);
        abort_if($job === null || ! AiMarketingAccess::canView($user, $job) || $job->status !== AiMarketingJob::SENT, 404, 'Skrip tidak ditemukan atau belum lolos audit.');

        return $job;
    }

    private function videoPath(AiMarketingJob $job): ?string
    {
        $path = (string) $job->video_path;
        if (! $job->isVideoMode() || $path === '' || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return $path;
    }

    /**
     * Skrip terakhir dari Nara, hanya kolom yang dibutuhkan editor.
     *
     * @return array<int, array<string, mixed>>
     */
    private function scripts(AiMarketingJob $job): array
    {
        $key = 'editor_scripts_'.$job->id;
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

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $memo = [];
}
