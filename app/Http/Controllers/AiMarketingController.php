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
use App\Services\AiMarketing\ContextBuilder;
use App\Services\AiMarketing\DemoJob;
use App\Services\AiMarketing\JobPresenter;
use App\Services\AiMarketing\PipelineService;
use App\Services\Assistant\GeminiAssistant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Tim AI Marketing: lima agent AI menyiapkan ide sampai skrip,
 * lalu hasil yang lolos langsung dikirim ke NOT untuk orang yang dipilih.
 */
class AiMarketingController extends Controller
{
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
            'defaultModel' => $this->ai->model(),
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

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! AiMarketingAccess::canRun($user)) {
            return $this->accessRequired('ai_marketing.run', 'Jalankan Tim AI Marketing');
        }

        $validated = $request->validate([
            'target' => ['required', Rule::in(AgentRoster::ORDER)],
            'product_id' => ['nullable', 'integer', Rule::exists('master_skus', 'id')->where('is_active', true)],
            'goal' => ['required', Rule::in(array_keys(PipelineService::GOALS))],
            'platform' => ['required', Rule::in(array_keys(PipelineService::PLATFORMS))],
            'content_count' => ['required', 'integer', 'min:1', 'max:3'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'recipient_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])],
        ]);

        try {
            $job = $this->pipeline->create($user, $validated);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect('/ai-marketing/jobs/'.$job->id)
            ->with('success', 'Pekerjaan dimulai. Tim sedang bekerja dan halaman ini memperbarui sendiri.');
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
