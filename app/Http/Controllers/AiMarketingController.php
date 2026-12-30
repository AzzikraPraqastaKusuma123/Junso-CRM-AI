<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AiMarketingJob;
use App\Models\AiProductFact;
use App\Models\MasterSku;
use App\Models\User;
use App\Services\AiMarketing\AgentRoster;
use App\Services\AiMarketing\AiMarketingAccess;
use App\Services\AiMarketing\AiMarketingConfig;
use App\Services\AiMarketing\ContentLinkAnalyzer;
use App\Services\AiMarketing\ContextBuilder;
use App\Services\AiMarketing\DemoJob;
use App\Services\AiMarketing\JobPresenter;
use App\Services\AiMarketing\PipelineService;
use App\Services\Assistant\GeminiAssistant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Tim AI Marketing: lima agent AI menyiapkan ide sampai skrip,
 * lalu hasil yang lolos langsung dikirim ke NOT untuk orang yang dipilih.
 */
class AiMarketingController extends Controller
{
    private const VIDEO_MAX_KB = 200 * 1024;

    private const VIDEO_EXTENSIONS = [
        'mp4', 'm4v', 'mov', 'qt', 'webm', 'mkv', 'avi', 'wmv', 'asf', 'flv', 'f4v', '3gp', '3g2',
        'mpeg', 'mpg', 'mpe', 'm2v', 'ts', 'mts', 'm2ts', 'ogv', 'ogg',
    ];

    private const FILTERS = [
        'semua' => null,
        'berjalan' => [AiMarketingJob::RUNNING, AiMarketingJob::PAUSED],
        'perlu_dicek' => AiMarketingJob::ATTENTION_STATUSES,
        'terkirim' => [AiMarketingJob::SENT],
        'dihentikan' => [AiMarketingJob::STOPPED],
    ];

    public function __construct(
        private readonly PipelineService $pipeline,
        private readonly JobPresenter $presenter,
        private readonly AiMarketingConfig $config,
        private readonly ContextBuilder $context,
        private readonly GeminiAssistant $ai,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $filter = array_key_exists((string) $request->query('status'), self::FILTERS) ? (string) $request->query('status') : 'semua';
        $settings = $this->config->settings();

        $base = AiMarketingAccess::scopeVisible(AiMarketingJob::query(), $user);
        $counts = [];
        foreach (self::FILTERS as $key => $statuses) {
            $counts[$key] = (clone $base)->when($statuses !== null, fn ($q) => $q->whereIn('status', $statuses))->count();
        }

        $jobs = (clone $base)
            ->when(self::FILTERS[$filter] !== null, fn ($q) => $q->whereIn('status', self::FILTERS[$filter]))
            ->with([
                'creator:id,name',
                'recipient',
                'product:id,name',
                'steps' => fn ($q) => $q->select(['id', 'ai_marketing_job_id', 'agent', 'status', 'passed', 'score', 'round', 'attempt']),
            ])
            ->latest('id')
            ->limit(40)
            ->get();

        $products = $this->context->products();
        $facts = $this->context->facts();
        $canBrand = AiMarketingAccess::canManageBrand($user);

        return Inertia::render('ai-marketing/index', [
            'agents' => AgentRoster::forFrontend($settings['qc_threshold']),
            'jobs' => $jobs->map(fn (AiMarketingJob $j) => $this->presenter->summary($j))->values(),
            'filter' => $filter,
            'counts' => $counts,
            'products' => $products->map(fn (MasterSku $p): array => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'stock' => (int) $p->stock_on_hand,
                'low' => (int) $p->stock_on_hand <= max(10, (int) $p->safety_buffer),
                'has_facts' => (bool) $facts->get($p->id)?->isComplete(),
            ])->values(),
            'goals' => PipelineService::GOALS,
            'platforms' => PipelineService::PLATFORMS,
            'access' => AiMarketingAccess::forFrontend($user),
            'recipients' => $this->recipients(),
            'defaultRecipient' => in_array($user->userRole(), [UserRole::Owner, UserRole::Karyawan], true) ? $user->id : null,
            'aiReady' => $this->ai->isConfigured(),
            'aiProvider' => $this->ai->provider(),
            'defaultModel' => $this->ai->model(),
            'maxDirectUploadBytes' => $this->maxDirectUploadBytes(),
            'usage' => ['today' => $this->pipeline->todayCount($user), 'limit' => $settings['daily_jobs_per_user']],
            'readiness' => [
                'brand' => $this->config->brandFilled(),
                'products_total' => $products->count(),
                'products_filled' => $products->filter(fn (MasterSku $p) => (bool) $facts->get($p->id)?->isComplete())->count(),
            ],
            'brand' => $canBrand ? $this->config->brand() : null,
            'productFacts' => $canBrand ? $products->map(function (MasterSku $p) use ($facts): array {
                /** @var AiProductFact|null $f */
                $f = $facts->get($p->id);

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'bpom_number' => (string) ($f?->bpom_number ?? ''),
                    'ingredients' => (string) ($f?->ingredients ?? ''),
                    'official_claims' => $f?->officialClaims() ?? [],
                    'forbidden_claims' => $f?->forbiddenClaims() ?? [],
                    'notes' => (string) ($f?->notes ?? ''),
                    'complete' => (bool) $f?->isComplete(),
                ];
            })->values() : null,
            'settings' => AiMarketingAccess::canManageSettings($user) ? $settings : null,
            'preselect' => AgentRoster::isAgent($request->query('agent')) ? $request->query('agent') : null,
            'linkAnalysis' => fn (): array => ContentLinkAnalysisController::pageProps($user, app(ContentLinkAnalyzer::class)),
        ]);
    }

    public function show(Request $request, AiMarketingJob $aiMarketingJob): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(AiMarketingAccess::canView($user, $aiMarketingJob), 403);

        $aiMarketingJob->load(['creator:id,name', 'recipient', 'product:id,name,sku', 'steps']);

        return Inertia::render('ai-marketing/show', [
            'job' => $this->presenter->detail($aiMarketingJob, $user),
            'agents' => AgentRoster::forFrontend($this->config->settings()['qc_threshold']),
            'demo' => false,
            'focus' => AgentRoster::isAgent($request->query('agent')) ? $request->query('agent') : null,
        ]);
    }

    /** Mode Presentasi: contoh hasil tanpa AI dan tanpa disimpan. */
    public function demo(Request $request, DemoJob $demo): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(AiMarketingAccess::isLead($user), 403);

        $validated = $request->validate([
            'target' => ['nullable', Rule::in(AgentRoster::ORDER)],
            'product_id' => ['nullable', 'integer'],
            'goal' => ['nullable', Rule::in(array_keys(PipelineService::GOALS))],
            'platform' => ['nullable', Rule::in(array_keys(PipelineService::PLATFORMS))],
            'content_count' => ['nullable', 'integer', 'min:1', 'max:3'],
            'recipient_id' => ['nullable', 'integer'],
        ]);

        $target = $validated['target'] ?? 'ari';
        $product = isset($validated['product_id']) ? MasterSku::query()->find($validated['product_id']) : null;
        $recipient = isset($validated['recipient_id'])
            ? User::query()->where('is_active', true)->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])->find($validated['recipient_id'])
            : null;

        return Inertia::render('ai-marketing/show', [
            'job' => $demo->build($product, $target, $validated, $recipient),
            'agents' => AgentRoster::forFrontend($this->config->settings()['qc_threshold']),
            'demo' => true,
            'focus' => $target,
        ]);
    }

    /** Unggah potongan video (chunk) agar video sampai 200 MB tetap lolos walau batas PHP upload kecil. */
    public function uploadVideoChunk(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        // Rekaman layar untuk Analisis Link boleh diunggah semua akun yang membuka AI Marketing.
        abort_unless(AiMarketingAccess::canRun($user) || $request->routeIs('ai-marketing.link-analysis.chunk'), 403);

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,64}$/'],
            'chunk_index' => ['required', 'integer', 'min:0', 'max:250'],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:250'],
            'file_name' => ['required', 'string', 'max:191'],
            'file_mime' => ['nullable', 'string', 'max:80'],
            'chunk' => ['required', 'file'],
        ]);

        $ext = strtolower(pathinfo((string) $validated['file_name'], PATHINFO_EXTENSION));
        if (! in_array($ext, self::VIDEO_EXTENSIONS, true)) {
            return response()->json(['message' => 'Format video tidak didukung. Gunakan MP4, MOV, WebM, atau MKV.'], 422);
        }

        $uploadId = (string) $validated['upload_id'];
        $idx = (int) $validated['chunk_index'];
        $total = (int) $validated['total_chunks'];
        if ($idx >= $total) {
            return response()->json(['message' => 'Urutan potongan file tidak valid.'], 422);
        }

        $chunkDir = "ai-marketing-videos/chunks/{$user->id}/{$uploadId}";
        Storage::disk('local')->makeDirectory($chunkDir);
        /** @var UploadedFile $chunk */
        $chunk = $validated['chunk'];
        Storage::disk('local')->putFileAs($chunkDir, $chunk, "{$idx}.part");

        $allReady = true;
        $totalSize = 0;
        for ($i = 0; $i < $total; $i++) {
            $partPath = "{$chunkDir}/{$i}.part";
            if (! Storage::disk('local')->exists($partPath)) {
                $allReady = false;
                break;
            }
            $totalSize += Storage::disk('local')->size($partPath);
        }

        if ($totalSize > self::VIDEO_MAX_KB * 1024) {
            Storage::disk('local')->deleteDirectory($chunkDir);

            return response()->json(['message' => 'Ukuran video maksimal 200 MB.'], 422);
        }

        if (! $allReady) {
            return response()->json(['complete' => false, 'chunk_index' => $idx]);
        }

        $token = Str::random(32).'.'.$ext;
        $stagingDir = "ai-marketing-videos/staging/{$user->id}";
        Storage::disk('local')->makeDirectory($stagingDir);
        $targetRelative = "{$stagingDir}/{$token}";
        $targetFull = Storage::disk('local')->path($targetRelative);

        $out = fopen($targetFull, 'wb');
        if ($out === false) {
            return response()->json(['message' => 'Gagal menyusun file video di server.'], 500);
        }

        try {
            for ($i = 0; $i < $total; $i++) {
                $partFull = Storage::disk('local')->path("{$chunkDir}/{$i}.part");
                $in = fopen($partFull, 'rb');
                if ($in !== false) {
                    stream_copy_to_stream($in, $out);
                    fclose($in);
                }
            }
        } finally {
            fclose($out);
            Storage::disk('local')->deleteDirectory($chunkDir);
        }

        $rawDetected = strtolower((string) (@mime_content_type($targetFull) ?: ''));
        $head = strtolower((string) @file_get_contents($targetFull, false, null, 0, 512));
        if ($this->isDangerousActiveUpload($rawDetected, $head)) {
            @unlink($targetFull);

            return response()->json(['message' => 'File tidak valid atau mengandung konten terlarang. Unggah file video asli.'], 422);
        }

        $detectedMime = $this->safeVideoMime($rawDetected, $ext);

        $safeName = preg_replace('/[^\pL\pN._ -]+/u', '-', basename((string) $validated['file_name'])) ?: 'video.'.$ext;

        return response()->json([
            'complete' => true,
            'token' => $token,
            'name' => Str::limit($safeName, 180, ''),
            'mime' => $detectedMime,
            'size' => (int) filesize($targetFull),
        ]);
    }

    public function video(Request $request, AiMarketingJob $aiMarketingJob): BinaryFileResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(AiMarketingAccess::canView($user, $aiMarketingJob), 403);
        abort_if(! $aiMarketingJob->isVideoMode() || ! $aiMarketingJob->video_path, 404);
        abort_unless(Storage::disk('local')->exists($aiMarketingJob->video_path), 404);

        $fullPath = Storage::disk('local')->path($aiMarketingJob->video_path);
        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $safeMime = $this->safeVideoMime($aiMarketingJob->video_mime, $ext);

        return response()->file($fullPath, [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'Content-Type' => $safeMime,
            'Content-Disposition' => 'inline; filename="'.addslashes((string) ($aiMarketingJob->video_name ?: basename($fullPath))).'"',
        ]);
    }

    private function safeVideoMime(?string $mime, string $ext): string
    {
        $allowed = [
            'video/mp4',
            'video/quicktime',
            'video/webm',
            'video/x-matroska',
            'video/x-msvideo',
            'video/x-m4v',
            'video/mpeg',
            'video/ogg',
        ];
        $normalized = strtolower(trim((string) $mime));
        if (in_array($normalized, $allowed, true)) {
            return $normalized;
        }

        return match (strtolower($ext)) {
            'mov', 'qt' => 'video/quicktime',
            'webm' => 'video/webm',
            'mkv' => 'video/x-matroska',
            'avi' => 'video/x-msvideo',
            default => 'video/mp4',
        };
    }

    private function isDangerousActiveUpload(string $mime, string $head): bool
    {
        foreach (['text/html', 'application/xhtml', 'image/svg', 'javascript', 'x-php', 'text/xml', 'application/xml'] as $bad) {
            if ($mime !== '' && str_contains($mime, $bad)) {
                return true;
            }
        }
        $trimmed = ltrim($head);
        foreach (['<!doctype', '<html', '<script', '<svg', '<?php', '<?xml'] as $sig) {
            if (str_starts_with($trimmed, $sig)) {
                return true;
            }
        }

        return false;
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! AiMarketingAccess::canRun($user)) {
            return $this->accessRequired('ai_marketing.run', 'Jalankan Tim AI Marketing');
        }

        $validated = $request->validate([
            'mode' => ['nullable', Rule::in([AiMarketingJob::MODE_IDE, AiMarketingJob::MODE_VIDEO])],
            'target' => ['required', Rule::in(AgentRoster::ORDER)],
            'product_id' => ['nullable', 'integer', Rule::exists('master_skus', 'id')->where('is_active', true)],
            'goal' => ['required', Rule::in(array_keys(PipelineService::GOALS))],
            'platform' => ['required', Rule::in(array_keys(PipelineService::PLATFORMS))],
            'content_count' => ['required', 'integer', 'min:1', 'max:3'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'recipient_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])],
            'uploaded_video_token' => ['nullable', 'string', 'regex:/^[A-Za-z0-9._-]{10,80}$/'],
            'uploaded_video_name' => ['nullable', 'string', 'max:191'],
            'uploaded_video_mime' => ['nullable', 'string', 'max:80'],
            'kpi' => ['nullable', 'array'],
            'kpi.impressions' => ['nullable', 'numeric', 'min:0'],
            'kpi.link_clicks' => ['nullable', 'numeric', 'min:0'],
            'kpi.landing_page_views' => ['nullable', 'numeric', 'min:0'],
            'kpi.conversions' => ['nullable', 'numeric', 'min:0'],
            'kpi.ad_spend' => ['nullable', 'numeric', 'min:0'],
            'kpi.revenue' => ['nullable', 'numeric', 'min:0'],
            'kpi.target_link_clicks' => ['nullable', 'numeric', 'min:0'],
            'kpi.target_conversions' => ['nullable', 'numeric', 'min:0'],
            'kpi.target_cvr' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'kpi.target_cpa' => ['nullable', 'numeric', 'min:0'],
            'kpi.target_roas' => ['nullable', 'numeric', 'min:0'],
            'video' => [
                'bail',
                'nullable',
                'file',
                function (string $attribute, mixed $file, \Closure $fail): void {
                    if (! $file instanceof UploadedFile) {
                        return;
                    }
                    $ext = strtolower($file->getClientOriginalExtension());
                    $mime = strtolower((string) $file->getMimeType());
                    $head = strtolower((string) @file_get_contents($file->getRealPath() ?: '', false, null, 0, 512));
                    if ($this->isDangerousActiveUpload($mime, $head)) {
                        $fail('File tidak valid. Unggah file video asli (MP4, MOV, WebM, MKV, atau AVI).');

                        return;
                    }
                    if (! in_array($ext, self::VIDEO_EXTENSIONS, true) && ! str_starts_with($mime, 'video/')) {
                        $fail('File harus berupa video (MP4, MOV, WebM, MKV, atau AVI).');

                        return;
                    }
                    if ((int) ceil(($file->getSize() ?: 0) / 1024) > self::VIDEO_MAX_KB) {
                        $fail('Ukuran video maksimal 200 MB.');
                    }
                },
            ],
        ], [
            'video.uploaded' => 'Video gagal diunggah. Gunakan video lebih kecil atau coba unggah ulang.',
        ]);

        $mode = ($validated['mode'] ?? AiMarketingJob::MODE_IDE) === AiMarketingJob::MODE_VIDEO
            ? AiMarketingJob::MODE_VIDEO
            : AiMarketingJob::MODE_IDE;

        $videoMeta = [];
        if ($mode === AiMarketingJob::MODE_VIDEO) {
            $token = (string) ($validated['uploaded_video_token'] ?? '');
            $file = $request->file('video');

            if ($token !== '' && Storage::disk('local')->exists("ai-marketing-videos/staging/{$user->id}/{$token}")) {
                $staging = "ai-marketing-videos/staging/{$user->id}/{$token}";
                $dest = "ai-marketing-videos/{$user->id}/".Str::random(24).'-'.$token;
                Storage::disk('local')->makeDirectory("ai-marketing-videos/{$user->id}");
                Storage::disk('local')->move($staging, $dest);
                $full = Storage::disk('local')->path($dest);
                $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
                $detected = strtolower((string) (@mime_content_type($full) ?: ''));
                $videoMeta = [
                    'video_path' => $dest,
                    'video_name' => trim((string) ($validated['uploaded_video_name'] ?? '')) ?: $token,
                    'video_mime' => $this->safeVideoMime($detected, $ext),
                    'video_size' => (int) (filesize($full) ?: 0),
                ];
            } elseif ($file instanceof UploadedFile) {
                $stored = Storage::disk('local')->putFile("ai-marketing-videos/{$user->id}", $file);
                if (! $stored) {
                    return back()->with('error', 'Video gagal disimpan di server.');
                }
                $orig = preg_replace('/[^\pL\pN._ -]+/u', '-', $file->getClientOriginalName()) ?: 'video.mp4';
                $videoMeta = [
                    'video_path' => $stored,
                    'video_name' => Str::limit($orig, 180, ''),
                    'video_mime' => $this->safeVideoMime($file->getMimeType(), strtolower($file->getClientOriginalExtension())),
                    'video_size' => (int) ($file->getSize() ?? 0),
                ];
            } else {
                return back()->withErrors(['video' => 'Pilih video terlebih dahulu untuk dianalisis.']);
            }
        }

        try {
            $job = $this->pipeline->create($user, [...$validated, 'mode' => $mode, ...$videoMeta]);
        } catch (RuntimeException $e) {
            if (isset($videoMeta['video_path'])) {
                Storage::disk('local')->delete($videoMeta['video_path']);
            }

            return back()->with('error', $e->getMessage());
        }

        return redirect('/ai-marketing/jobs/'.$job->id)
            ->with('success', $mode === AiMarketingJob::MODE_VIDEO
                ? 'Video berhasil diunggah. Raka mulai menonton dan menganalisis video Anda.'
                : 'Pekerjaan dimulai. Tim sedang bekerja dan halaman ini memperbarui sendiri.');
    }

    /** Jalankan satu agent berikutnya. Dipanggil berulang oleh halaman selama pekerjaan berjalan. */
    public function advance(Request $request, AiMarketingJob $aiMarketingJob): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(AiMarketingAccess::canView($user, $aiMarketingJob), 403);

        // Langkah tetap selesai walau halaman ditutup di tengah jalan.
        ignore_user_abort(true);
        @set_time_limit(170);
        $this->pipeline->advance($aiMarketingJob);

        return redirect('/ai-marketing/jobs/'.$aiMarketingJob->id);
    }

    public function continue(Request $request, AiMarketingJob $aiMarketingJob): RedirectResponse
    {
        return $this->control($request, $aiMarketingJob, fn () => $this->pipeline->continueToEnd($aiMarketingJob), 'Pekerjaan dilanjutkan sampai Ari.');
    }

    public function retry(Request $request, AiMarketingJob $aiMarketingJob): RedirectResponse
    {
        return $this->control($request, $aiMarketingJob, fn () => $this->pipeline->retry($aiMarketingJob), 'Dicoba lagi.');
    }

    public function stop(Request $request, AiMarketingJob $aiMarketingJob): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->control($request, $aiMarketingJob, fn () => $this->pipeline->stop($aiMarketingJob, $user), 'Pekerjaan dihentikan.');
    }

    /** Hasil perlu dicek: minta Nara menulis ulang dengan catatan. */
    public function revise(Request $request, AiMarketingJob $aiMarketingJob): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate(['note' => ['required', 'string', 'max:1500']]);

        return $this->control($request, $aiMarketingJob, fn () => $this->pipeline->revise($aiMarketingJob, $user, $validated['note']), 'Catatan terkirim. Nara menulis ulang skrip.');
    }

    /** Hasil perlu dicek: tetap kirim ke NOT dengan peringatan. */
    public function send(Request $request, AiMarketingJob $aiMarketingJob): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->control($request, $aiMarketingJob, fn () => $this->pipeline->sendAnyway($aiMarketingJob, $user), 'Hasil dikirim ke NOT beserta catatan perlu dicek.');
    }

    public function updateBrand(Request $request): RedirectResponse
    {
        abort_unless(AiMarketingAccess::canManageBrand($request->user()), 403);

        $validated = $request->validate([
            'nama_brand' => ['nullable', 'string', 'max:60'],
            'tone' => ['nullable', 'string', 'max:500'],
            'gaya_bahasa' => ['nullable', 'string', 'max:500'],
            'target_audiens' => ['nullable', 'string', 'max:500'],
            'kata_terlarang' => ['nullable', 'string', 'max:3000'],
            'catatan' => ['nullable', 'string', 'max:1500'],
        ]);

        $this->config->saveBrand($validated);

        return back()->with('success', 'Profil brand Tim AI Marketing tersimpan.');
    }

    public function updateProductFacts(Request $request, MasterSku $masterSku): RedirectResponse
    {
        abort_unless(AiMarketingAccess::canManageBrand($request->user()), 403);

        $validated = $request->validate([
            'bpom_number' => ['nullable', 'string', 'max:60'],
            'ingredients' => ['nullable', 'string', 'max:2000'],
            'official_claims' => ['nullable', 'array', 'max:20'],
            'official_claims.*.claim' => ['required', 'string', 'max:200'],
            'official_claims.*.source' => ['nullable', 'string', 'max:300'],
            'forbidden_claims' => ['nullable', 'string', 'max:3000'],
            'notes' => ['nullable', 'string', 'max:1500'],
        ]);

        AiProductFact::query()->updateOrCreate(
            ['master_sku_id' => $masterSku->id],
            [
                'bpom_number' => trim((string) ($validated['bpom_number'] ?? '')) ?: null,
                'ingredients' => trim((string) ($validated['ingredients'] ?? '')) ?: null,
                'official_claims' => array_values(array_map(fn (array $c): array => [
                    'claim' => trim($c['claim']),
                    'source' => trim((string) ($c['source'] ?? '')),
                ], $validated['official_claims'] ?? [])),
                'forbidden_claims' => AiMarketingConfig::cleanList($validated['forbidden_claims'] ?? ''),
                'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
                'updated_by' => $request->user()->id,
            ],
        );

        return back()->with('success', "Data klaim {$masterSku->name} tersimpan.");
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        abort_unless(AiMarketingAccess::canManageSettings($request->user()), 403);

        $validated = $request->validate([
            'max_revisions' => ['required', 'integer', 'min:0', 'max:3'],
            'qc_threshold' => ['required', 'integer', 'min:50', 'max:95'],
            'daily_jobs_per_user' => ['required', 'integer', 'min:1', 'max:50'],
            'cleo_search' => ['required', 'boolean'],
            'models' => ['nullable', 'array'],
            'models.*' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9.\-]*$/i'],
        ]);

        $this->config->saveSettings($validated);

        return back()->with('success', 'Pengaturan Tim AI Marketing tersimpan.');
    }

    /** @return list<array<string, mixed>> */
    private function recipients(): array
    {
        return User::query()
            ->where('is_active', true)
            ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
            ->orderByRaw('role = ? desc', [UserRole::Owner->value])
            ->orderBy('name')
            ->get()
            ->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'role_label' => $u->userRole()->label(),
                'avatar_url' => $u->avatarUrl(),
                'avatar_preset' => $u->resolvedAvatarPreset(),
                'variant' => $u->userRole() === UserRole::Owner ? 'owner' : 'karyawan',
            ])
            ->values()
            ->all();
    }

    private function maxDirectUploadBytes(): int
    {
        $parse = function (string $val): int {
            $v = trim($val);
            if ($v === '' || $v === '-1' || $v === '0') {
                return 200 * 1024 * 1024;
            }
            $unit = strtolower(substr($v, -1));
            $num = (int) $v;

            return match ($unit) {
                'g' => $num * 1024 * 1024 * 1024,
                'm' => $num * 1024 * 1024,
                'k' => $num * 1024,
                default => $num,
            };
        };

        $min = min($parse((string) ini_get('upload_max_filesize')), $parse((string) ini_get('post_max_size')));

        return max(512 * 1024, (int) floor($min * 0.75));
    }

    private function control(Request $request, AiMarketingJob $job, callable $action, string $success): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(AiMarketingAccess::canControl($user, $job), 403);

        try {
            $action();
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $success);
    }

    private function accessRequired(string $permission, string $label): RedirectResponse
    {
        return back()
            ->with('error', "Anda belum punya izin \"{$label}\". Minta akses ke Administrator terlebih dahulu.")
            ->with('access_required', $permission);
    }
}
