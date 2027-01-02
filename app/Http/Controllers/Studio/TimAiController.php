<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\MasterSku;
use App\Models\SocialPost;
use App\Models\StudioClaudeKey;
use App\Models\StudioProject;
use App\Services\Studio\ScriptTimeline;
use App\Services\Studio\StudioCrm;
use App\Services\Studio\StudioMedia;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Alur gabungan dengan Tim AI Marketing di CRM:
 * skrip yang lolos audit menjadi proyek editor, lalu video jadi dikirim ke Upload Konten.
 * Semua data dibaca langsung dari database CRM, tanpa panggilan lewat internet.
 */
class TimAiController extends Controller
{
    /** Halaman Skrip Tim AI: daftar skrip siap diproduksi. */
    public function index(Request $request, StudioCrm $crm): Response
    {
        $user = $request->user();
        $error = null;
        $jobs = [];
        try {
            $jobs = $crm->jobs($user);
        } catch (\Throwable $e) {
            report($e);
            $error = 'Skrip Tim AI belum bisa dimuat. Coba lagi sebentar.';
        }

        $projects = StudioProject::query()
            ->where('user_id', $user->id)
            ->whereNotNull('crm_job_id')
            ->get(['id', 'crm_job_id', 'crm_konten'])
            ->mapWithKeys(fn (StudioProject $p): array => [$p->crm_job_id.'-'.$p->crm_konten => $p->id]);

        return Inertia::render('tim-ai', [
            'jobs' => $jobs,
            'projects' => $projects,
            'error' => $error,
            'crmAiUrl' => '/ai-marketing',
        ]);
    }

    /** Buka atau buat proyek dari satu skrip. Proyek yang sudah ada dibuka lagi, tidak dibuat dobel. */
    public function open(Request $request, int $job, int $konten, ScriptTimeline $timeline, StudioCrm $crm): RedirectResponse
    {
        if (StudioClaudeKey::blocks($request->user())) {
            return redirect()->route('studio.claude.show')->with('error', 'Sambungkan Claude dulu. Studio Editor AI wajib tersambung dengan Claude sebelum membuat proyek.');
        }
        $user = $request->user();
        $existing = StudioProject::query()->where('user_id', $user->id)->where('crm_job_id', $job)->where('crm_konten', $konten)->first();
        if ($existing !== null) {
            return redirect()->route('studio.projects.show', $existing);
        }

        try {
            $model = $crm->viewable($user, $job);
        } catch (HttpException) {
            return redirect()->route('studio.tim-ai.index')->with('error', 'Skrip tidak ditemukan atau belum lolos audit Ari.');
        }
        $detail = $crm->job($user, $job);

        $script = ((array) ($detail['konten'] ?? []))[$konten] ?? null;
        if (! is_array($script)) {
            return redirect()->route('studio.tim-ai.index')->with('error', 'Konten nomor itu tidak ada di skrip.');
        }

        $product = is_array($detail['product'] ?? null) ? $detail['product'] : null;
        $raw = ! empty($detail['has_video']) ? ['src' => "/studio/crm/tim-ai/{$job}/video", 'name' => (string) ($detail['video_name'] ?? 'Video mentah')] : null;
        $built = $timeline->build($script, $product, $raw, $job, $konten);

        $project = StudioProject::query()->create([
            'user_id' => $user->id,
            'title' => mb_substr(trim((string) ($script['judul'] ?? '')) ?: 'Skrip Tim AI #'.$job, 0, 120),
            'aspect' => '9:16',
            'data' => $built['data'],
            'meta' => StudioProject::withInitialAudit(
                $user,
                'skrip_tim_ai',
                'Membuat proyek dari Skrip Tim AI #'.$job,
                is_array($built['meta'] ?? null) ? $built['meta'] : [],
            ),
            'duration' => $built['duration'],
            'crm_job_id' => $job,
            'crm_konten' => $konten,
        ]);

        try {
            $crm->markEditing($user, $model, $konten, route('studio.projects.show', $project));
        } catch (\Throwable $e) {
            report($e);
        }

        return redirect()->route('studio.projects.show', $project);
    }

    /**
     * Susun ulang skrip proyek menjadi video animasi dengan aturan terbaru.
     * Tidak menyimpan apa pun: editor yang menerapkan hasilnya, jadi bisa diurungkan.
     * Rekaman per adegan, musik, dan semua media di proyek tetap ada.
     */
    public function rebuild(Request $request, StudioProject $project, ScriptTimeline $timeline, StudioMedia $media): JsonResponse
    {
        abort_unless($project->isOwnedBy($request->user()), 403);
        $meta = (array) ($project->meta ?? []);
        $adegan = array_values(array_filter((array) ($meta['adegan'] ?? []), 'is_array'));
        if ($adegan === []) {
            return response()->json(['ok' => false, 'message' => 'Proyek ini tidak berasal dari skrip.'], 422);
        }

        $old = (array) ($project->data ?? []);
        $assets = array_values(array_filter((array) ($old['assets'] ?? []), 'is_array'));
        $tracks = array_values(array_filter((array) ($old['tracks'] ?? []), 'is_array'));
        $clips = array_values(array_filter((array) ($old['clips'] ?? []), 'is_array'));

        $product = null;
        if (is_array($meta['product'] ?? null)) {
            $photo = collect($assets)->first(fn (array $a): bool => ($a['kind'] ?? null) === 'image' && ! empty($a['productId']) && str_starts_with((string) ($a['src'] ?? ''), '/studio/crm-gambar?u='));
            $query = [];
            if ($photo !== null) {
                parse_str((string) parse_url((string) $photo['src'], PHP_URL_QUERY), $query);
            }
            $productId = (int) ($meta['product']['id'] ?? 0);
            $imageUrl = is_string($query['u'] ?? null) && $query['u'] !== '' ? $query['u'] : null;
            if ($imageUrl === null && $productId > 0) {
                $dbImage = MasterSku::query()->whereKey($productId)->value('image_url');
                $imageUrl = is_string($dbImage) && trim($dbImage) !== '' ? trim($dbImage) : null;
            }
            $product = ['id' => $productId, 'name' => (string) ($meta['product']['name'] ?? ''), 'image_url' => $imageUrl];
        }
        $rawAsset = collect($assets)->first(fn (array $a): bool => ($a['kind'] ?? null) === 'video' && str_starts_with((string) ($a['src'] ?? ''), '/studio/crm/tim-ai/'));
        $raw = ! empty($meta['raw_video']) && $rawAsset !== null ? ['src' => (string) $rawAsset['src'], 'name' => (string) ($rawAsset['name'] ?? 'Video mentah')] : null;

        // Waktu adegan ditulis ulang dari detik yang tersimpan, jadi susunan baru tepat sama waktunya.
        $konten = [
            'judul' => (string) ($meta['judul'] ?? $project->title),
            'platform' => (string) ($meta['platform'] ?? 'TikTok'),
            'durasi_detik' => (int) ceil((float) (end($adegan)['end'] ?? 30)),
            'hook' => (string) ($meta['hook'] ?? ''),
            'cta' => (string) ($meta['cta'] ?? ''),
            'adegan' => array_map(fn (array $s): array => [
                'waktu' => ((float) ($s['start'] ?? 0)).'-'.((float) ($s['end'] ?? 0)).' detik',
                'visual' => (string) ($s['visual'] ?? ''),
                'naskah' => (string) ($s['naskah'] ?? ''),
                'teks_layar' => (string) ($s['teks_layar'] ?? ''),
            ], $adegan),
        ];
        $built = $timeline->build($konten, $product, $raw, $project->crm_job_id, $project->crm_konten, (string) ($meta['source'] ?? 'tim-ai'));
        $data = $built['data'];

        // Pakai lagi media yang sudah ada di proyek bila alamatnya sama, supaya tidak dobel di Media.
        $bySrc = collect($assets)->filter(fn (array $a): bool => ! empty($a['src']))->keyBy('src');
        $remap = [];
        foreach ($data['assets'] as $a) {
            if (isset($bySrc[$a['src']])) {
                $remap[$a['id']] = $bySrc[$a['src']]['id'];
            } else {
                $assets[] = $a;
            }
        }
        $newClips = array_map(fn (array $c): array => isset($c['assetId'], $remap[$c['assetId']]) ? ['assetId' => $remap[$c['assetId']]] + $c : $c, $data['clips']);

        // Rekaman per adegan, lapisan visual kustom/MCP, dan semua lapisan audio tetap seperti sebelumnya.
        $generatedVisualNames = ['Teks', 'Subtitle', 'Ajakan', 'Video', 'Latar'];
        $keep = array_values(array_filter($tracks, fn (array $t): bool => ($t['kind'] ?? null) === 'audio'
            || (($t['kind'] ?? null) === 'visual' && ! in_array((string) ($t['name'] ?? ''), $generatedVisualNames, true))));
        $keepIds = array_column($keep, 'id');
        $visual = array_values(array_filter($data['tracks'], fn (array $t): bool => $t['kind'] === 'visual'));
        $audio = array_values(array_filter($keep, fn (array $t): bool => $t['kind'] === 'audio'));
        if ($audio === []) {
            $audio = array_values(array_filter($data['tracks'], fn (array $t): bool => $t['kind'] === 'audio'));
        }
        $rekaman = array_values(array_filter($keep, fn (array $t): bool => $t['kind'] === 'visual'));
        if ($rekaman !== []) {
            $at = array_search('Video', array_column($visual, 'name'), true);
            array_splice($visual, $at === false ? count($visual) : $at, 0, $rekaman);
        }

        // Susunan lama dicadangkan di server, jadi tetap bisa dipulihkan walau tab sudah ditutup.
        $backupAt = $clips !== [] ? $media->saveBackup($project, $old) : $media->backupAt($project);

        return response()->json(['ok' => true, 'backup_at' => $backupAt, 'data' => [
            'version' => 1,
            'tracks' => array_merge($visual, $audio),
            'clips' => array_merge($newClips, array_values(array_filter($clips, fn (array $c): bool => in_array($c['trackId'] ?? null, $keepIds, true)))),
            'assets' => $assets,
        ]]);
    }

    /** Susunan timeline sebelum terakhir kali disusun ulang. Diterapkan di editor, jadi masih bisa diurungkan. */
    public function restore(Request $request, StudioProject $project, StudioMedia $media): JsonResponse
    {
        abort_unless($project->isOwnedBy($request->user()), 403);
        $backup = $media->backup($project);
        if ($backup === null) {
            return response()->json(['ok' => false, 'message' => 'Belum ada cadangan susunan untuk proyek ini.'], 404);
        }

        return response()->json(['ok' => true, 'at' => $backup['at'], 'data' => $backup['data']]);
    }

    /** Video mentah dari Tim AI Marketing, langsung dari penyimpanan CRM. Hak lihat dicek setiap kali. */
    public function video(Request $request, int $job, StudioCrm $crm): BinaryFileResponse
    {
        $path = $crm->videoPath($crm->viewable($request->user(), $job));
        abort_if($path === null, 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => 'video/mp4',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Satu potongan video jadi, disimpan langsung di CRM untuk Upload Konten. */
    public function chunk(Request $request, StudioProject $project, StudioCrm $crm): JsonResponse
    {
        abort_unless($project->isOwnedBy($request->user()), 403);
        $data = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9]{16,40}$/'],
            'index' => ['required', 'integer', 'min:0', 'max:999'],
            'total' => ['required', 'integer', 'min:1', 'max:1000'],
            'size' => ['required', 'integer', 'min:1', 'max:'.(200 * 1024 * 1024)],
            'chunk' => ['required', 'file', 'max:4096'],
        ]);

        return $this->guard(fn () => $crm->storeChunk($request->user(), $data, $request->file('chunk')));
    }

    /** Video jadi masuk Upload Konten CRM sebagai draf, lengkap dengan jadwal tayang. */
    public function send(Request $request, StudioProject $project, StudioCrm $crm): JsonResponse
    {
        abort_unless($project->isOwnedBy($request->user()), 403);
        $data = $request->validate([
            'path' => ['required', 'string', 'max:200'],
            'title' => ['nullable', 'string', 'max:200'],
            'caption' => ['nullable', 'string', 'max:5000'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(SocialPost::PLATFORMS)],
            'duration' => ['nullable', 'numeric', 'min:0', 'max:3600'],
            'width' => ['nullable', 'integer', 'min:0', 'max:8000'],
            'height' => ['nullable', 'integer', 'min:0', 'max:8000'],
            'times' => ['nullable', 'array'],
            'times.*' => ['nullable', 'date_format:Y-m-d H:i'],
        ]);

        return $this->guard(function () use ($request, $project, $crm, $data): array {
            $result = $crm->send($request->user(), $data + [
                'name' => mb_substr($project->title, 0, 150).'.mp4',
                'job_id' => $project->crm_job_id,
                'konten' => $project->crm_konten,
            ]);

            $platformsLabel = implode(', ', array_map('strtoupper', $data['platforms']));
            $project->forceFill([
                'meta' => $project->buildAuditMetaForEvent(
                    $request->user(),
                    'kirim_crm',
                    'Mengirim video jadi ke Upload Konten ('.$platformsLabel.')',
                    (int) $project->revision,
                ),
            ])->saveQuietly();

            return $result + ['history' => $project->auditSummary()['history']];
        });
    }

    /** Usulan jam tayang dari data views Junso, tanpa AI. */
    public function bestTimes(Request $request, StudioCrm $crm): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(SocialPost::PLATFORMS)],
        ]);

        return $this->guard(fn () => $crm->bestTimes($request->user(), $data['date'], $data['platforms']));
    }

    /** Pesan yang jelas untuk editor bila permintaan ditolak, tanpa membocorkan detail server. */
    private function guard(callable $call): JsonResponse
    {
        try {
            return response()->json($call());
        } catch (HttpException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], $e->getStatusCode());
        } catch (QueryException $e) {
            // Kesalahan database tidak boleh tampil ke pengguna; dicatat di log seperti biasa.
            throw $e;
        } catch (RuntimeException $e) {
            // Penolakan dari Upload Konten, misalnya file tidak ditemukan atau jadwal tidak sah.
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
