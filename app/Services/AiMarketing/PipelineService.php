<?php

namespace App\Services\AiMarketing;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\AiMarketingJob;
use App\Models\DailyTask;
use App\Models\MasterSku;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\Assistant\GeminiAssistant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Menjalankan Tim AI Marketing satu langkah demi satu langkah:
 * Raka, Cleo, Nara, Tara, Ari, lalu hasil yang lolos langsung dikirim ke NOT.
 *
 * Setiap langkah dijalankan terpisah supaya tidak melewati batas waktu
 * server, dan dikunci supaya satu pekerjaan tidak diproses dua kali.
 */
class PipelineService
{
    public const TZ = 'Asia/Jakarta';

    public const GOALS = [
        'penjualan' => 'Mendorong penjualan',
        'edukasi' => 'Edukasi perawatan kulit',
        'awareness' => 'Mengenalkan brand',
        'promo_event' => 'Promo atau event',
    ];

    public const PLATFORMS = [
        'tiktok' => 'TikTok',
        'instagram' => 'Instagram Reels',
        'shopee_video' => 'Shopee Video',
        'semua' => 'Semua platform',
    ];

    public function __construct(
        private readonly GeminiAssistant $ai,
        private readonly AiMarketingConfig $config,
        private readonly ContextBuilder $context,
        private readonly ClaimGuard $guard,
        private readonly ActivityService $activity,
    ) {}

    // ------------------------------------------------------------------
    // Membuat dan mengendalikan pekerjaan
    // ------------------------------------------------------------------

    /** @param  array<string, mixed>  $input */
    public function create(User $user, array $input): AiMarketingJob
    {
        if (! $this->ai->isConfigured()) {
            throw new RuntimeException('AI belum diatur. Minta Administrator mengisi kunci AI di Setelan API.');
        }

        $limit = $this->config->settings()['daily_jobs_per_user'];
        if ($this->todayCount($user) >= $limit) {
            throw new RuntimeException("Batas {$limit} pekerjaan per hari untuk akun Anda sudah tercapai. Minta Administrator menaikkan batas di Pengaturan Tim AI Marketing.");
        }

        $target = AgentRoster::isAgent($input['target'] ?? null) ? (string) $input['target'] : 'ari';
        $product = isset($input['product_id']) ? MasterSku::query()->find($input['product_id']) : null;

        $job = AiMarketingJob::query()->create([
            'created_by' => $user->id,
            'recipient_id' => isset($input['recipient_id']) ? (int) $input['recipient_id'] : null,
            'master_sku_id' => $product?->id,
            'brief' => [
                'produk' => $product?->name,
                'tujuan' => array_key_exists((string) ($input['goal'] ?? ''), self::GOALS) ? $input['goal'] : 'penjualan',
                'platform' => array_key_exists((string) ($input['platform'] ?? ''), self::PLATFORMS) ? $input['platform'] : 'tiktok',
                'jumlah_konten' => max(1, min(3, (int) ($input['content_count'] ?? 2))),
                'catatan' => mb_substr(trim((string) ($input['notes'] ?? '')), 0, 1000),
            ],
            'target_agent' => $target,
            'status' => AiMarketingJob::RUNNING,
            'next_agent' => 'raka',
            'status_message' => 'Raka mulai mencari ide.',
        ]);

        $this->activity->record(
            $user,
            'Tim AI Marketing',
            "{$user->name} memulai pekerjaan Tim AI Marketing #{$job->id}".($product ? " untuk {$product->name}" : ''),
            null,
            '/ai-marketing/jobs/'.$job->id,
        );

        return $job;
    }

    public function todayCount(User $user): int
    {
        $start = now(self::TZ)->startOfDay()->utc();

        return AiMarketingJob::query()
            ->where('created_by', $user->id)
            ->where('created_at', '>=', $start)
            ->count();
    }

    public function continueToEnd(AiMarketingJob $job): void
    {
        if ($job->status !== AiMarketingJob::PAUSED) {
            throw new RuntimeException('Pekerjaan ini tidak sedang berhenti.');
        }

        $job->update([
            'target_agent' => 'ari',
            'status' => AiMarketingJob::RUNNING,
            'status_message' => AgentRoster::name((string) $job->next_agent).' melanjutkan pekerjaan.',
        ]);
    }

    public function retry(AiMarketingJob $job): void
    {
        if ($job->status !== AiMarketingJob::FAILED || ! AgentRoster::isAgent($job->next_agent)) {
            throw new RuntimeException('Pekerjaan ini tidak sedang gagal.');
        }

        $job->update([
            'status' => AiMarketingJob::RUNNING,
            'status_message' => AgentRoster::name((string) $job->next_agent).' mencoba lagi.',
        ]);
    }

    public function stop(AiMarketingJob $job, User $user): void
    {
        if (! in_array($job->status, [AiMarketingJob::RUNNING, AiMarketingJob::PAUSED, AiMarketingJob::FAILED, AiMarketingJob::NEEDS_REVIEW], true)) {
            throw new RuntimeException('Pekerjaan ini sudah selesai.');
        }

        $job->update([
            'status' => AiMarketingJob::STOPPED,
            'next_agent' => null,
            'finished_at' => now(),
            'status_message' => "Dihentikan oleh {$user->name}.",
        ]);
    }

    /**
     * Manusia meminta Nara memperbaiki skrip yang belum lolos pemeriksaan.
     */
    public function revise(AiMarketingJob $job, User $user, ?string $note): void
    {
        if ($job->status !== AiMarketingJob::NEEDS_REVIEW) {
            throw new RuntimeException('Revisi hanya untuk pekerjaan yang perlu dicek.');
        }

        $note = mb_substr(trim((string) $note), 0, 1500);
        if ($note === '') {
            throw new RuntimeException('Tulis catatan revisi supaya Nara tahu apa yang harus diperbaiki.');
        }
        if ($job->latestStep('nara') === null) {
            throw new RuntimeException('Belum ada skrip yang bisa direvisi. Hentikan pekerjaan ini lalu buat pekerjaan baru.');
        }

        $flags = (array) ($job->flags ?? []);
        $flags['nara_feedback'] = ["Catatan {$user->name}: {$note}"];
        $job->flags = $flags;
        $job->status = AiMarketingJob::RUNNING;
        $job->next_agent = 'nara';
        $job->target_agent = 'ari';
        $job->human_revisions = $job->human_revisions + 1;
        $job->revision_count = 0;
        $job->finished_at = null;
        $job->status_message = "Catatan revisi dari {$user->name}. Nara menulis ulang skrip.";
        $this->remember($job, $user, 'revise', $note);
        $job->save();

        $this->activity->record($user, 'Tim AI Marketing', "{$user->name} meminta revisi konten AI #{$job->id}: {$this->headline($job)}", null, '/ai-marketing/jobs/'.$job->id);
    }

    /**
     * Manusia tetap mengirim hasil yang belum lolos pemeriksaan ke NOT, lengkap dengan peringatannya.
     */
    public function sendAnyway(AiMarketingJob $job, User $user): void
    {
        if ($job->status !== AiMarketingJob::NEEDS_REVIEW) {
            throw new RuntimeException('Pekerjaan ini tidak sedang perlu dicek.');
        }
        if ($job->latestStep('nara') === null) {
            throw new RuntimeException('Belum ada skrip yang bisa dikirim ke NOT.');
        }

        $warning = (string) $job->status_message;
        $this->remember($job, $user, 'send', '');
        $this->deliver($job, $user, $warning);
        $job->save();
    }

    /** Catat tindakan manusia pada pekerjaan. */
    private function remember(AiMarketingJob $job, User $user, string $type, string $note): void
    {
        $history = (array) ($job->decisions ?? []);
        $history[] = [
            'type' => $type,
            'note' => $note,
            'by' => $user->name,
            'by_id' => $user->id,
            'at' => now()->toIso8601String(),
        ];

        $job->decisions = $history;
        $job->decision = $type;
        $job->decided_by = $user->id;
        $job->decided_at = now();
    }

    // ------------------------------------------------------------------
    // Menjalankan satu langkah
    // ------------------------------------------------------------------

    /**
     * Jalankan agent berikutnya. Mengembalikan true bila ada langkah yang diproses.
     */
    public function advance(AiMarketingJob $job): bool
    {
        $lock = Cache::lock('ai-marketing-job:'.$job->id, 300);
        if (! $lock->get()) {
            return false;
        }

        try {
            $job->refresh();
            if ($job->status !== AiMarketingJob::RUNNING || ! AgentRoster::isAgent($job->next_agent)) {
                return false;
            }

            $agent = (string) $job->next_agent;
            $settings = $this->config->settings();
            $needed = $agent === 'cleo' && $this->searchEnabled($settings) ? 2 : 1;

            if ($job->ai_calls + $needed > $this->config->maxCalls($job->human_revisions)) {
                $this->needsReview($job, 'Batas panggilan AI untuk pekerjaan ini sudah habis. Hasil belum dikirim ke NOT.');
                $job->save();

                return true;
            }

            $attempt = $job->steps()->where('agent', $agent)->where('round', $job->human_revisions)->count() + 1;
            $t0 = hrtime(true);

            try {
                $result = match ($agent) {
                    'raka' => $this->runRaka($job, $settings),
                    'cleo' => $this->runCleo($job, $settings),
                    'nara' => $this->runNara($job, $settings),
                    'tara' => $this->runTara($job, $settings),
                    'ari' => $this->runAri($job, $settings),
                };
            } catch (Throwable $e) {
                $message = match (true) {
                    $e instanceof ConnectionException => 'Koneksi ke AI terputus atau terlalu lama. Coba lagi.',
                    $e instanceof RuntimeException => $e->getMessage(),
                    default => 'Terjadi kendala teknis. Coba lagi.',
                };
                Log::warning('Tim AI Marketing: langkah gagal', ['job' => $job->id, 'agent' => $agent, 'error' => $e->getMessage()]);

                $job->steps()->create([
                    'agent' => $agent,
                    'round' => $job->human_revisions,
                    'attempt' => $attempt,
                    'status' => 'failed',
                    'error' => mb_substr($message, 0, 500),
                    'duration_ms' => (int) round((hrtime(true) - $t0) / 1_000_000),
                ]);
                if ($this->stillRunning($job)) {
                    $job->update([
                        'status' => AiMarketingJob::FAILED,
                        'status_message' => AgentRoster::name($agent).' gagal: '.$message,
                    ]);
                }

                return true;
            }

            $job->steps()->create([
                'agent' => $agent,
                'round' => $job->human_revisions,
                'attempt' => $attempt,
                'status' => 'done',
                'passed' => $result['passed'],
                'score' => $result['score'] ?? null,
                'output' => $result['output'],
                'sources' => $result['sources'] ?? null,
                'feedback' => $result['feedback_used'] ?? null,
                'model' => $result['model'] ?? null,
                'tokens' => (int) ($result['tokens'] ?? 0),
                'duration_ms' => (int) round((hrtime(true) - $t0) / 1_000_000),
            ]);

            $job->ai_calls += (int) $result['calls'];
            $job->total_tokens += (int) ($result['tokens'] ?? 0);

            // Dihentikan saat agent bekerja: hasilnya tetap tercatat, status tidak diubah.
            if (! $this->stillRunning($job)) {
                AiMarketingJob::query()->whereKey($job->id)->update([
                    'ai_calls' => $job->ai_calls,
                    'total_tokens' => $job->total_tokens,
                ]);

                return true;
            }

            $this->transition($job, $agent, $result, $settings);
            $job->save();

            return true;
        } finally {
            $lock->release();
        }
    }

    /** Status terbaru di database, bukan salinan di memori. */
    private function stillRunning(AiMarketingJob $job): bool
    {
        return AiMarketingJob::query()->whereKey($job->id)->value('status') === AiMarketingJob::RUNNING;
    }

    /**
     * Tentukan agent berikutnya dan status pekerjaan setelah satu agent selesai.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $settings
     */
    private function transition(AiMarketingJob $job, string $agent, array $result, array $settings): void
    {
        $max = (int) $settings['max_revisions'];
        $stopHere = $job->target_agent === $agent;
        $flags = (array) ($job->flags ?? []);

        switch ($agent) {
            case 'raka':
                if (! $result['passed']) {
                    $job->status = AiMarketingJob::FAILED;
                    $job->next_agent = 'raka';
                    $job->status_message = 'Raka tidak menghasilkan ide. Klik Coba lagi atau ubah brief.';

                    return;
                }
                $job->next_agent = 'cleo';
                $job->status_message = $stopHere ? 'Berhenti di Raka sesuai pilihan.' : 'Cleo memeriksa klaim setiap ide.';
                break;

            case 'cleo':
                if (! $result['passed']) {
                    $job->status = AiMarketingJob::FAILED;
                    $job->next_agent = 'raka';
                    $job->status_message = 'Semua ide gugur di pemeriksaan klaim Cleo. Klik Coba lagi supaya Raka membuat ide baru, atau buat pekerjaan baru dengan brief lain.';

                    return;
                }
                $job->next_agent = 'nara';
                $job->status_message = $stopHere ? 'Berhenti di Cleo sesuai pilihan.' : 'Nara menulis skrip dari ide yang lolos.';
                break;

            case 'nara':
                unset($flags['nara_feedback']);
                $flags['judul'] = mb_substr((string) ($result['output']['konten'][0]['judul'] ?? ''), 0, 160);
                $job->flags = $flags;
                $job->next_agent = 'tara';
                $job->status_message = $stopHere ? 'Berhenti di Nara sesuai pilihan.' : 'Tara menilai kualitas skrip.';
                break;

            case 'tara':
                if ($result['passed']) {
                    $job->next_agent = 'ari';
                    $job->status_message = $stopHere ? 'Berhenti di Tara sesuai pilihan.' : 'Ari melakukan audit akhir.';
                    break;
                }

                if ($job->revision_count < $max) {
                    $job->revision_count++;
                    $flags['nara_feedback'] = $result['feedback'] ?? [];
                    $job->flags = $flags;
                    $job->next_agent = 'nara';
                    $job->status_message = "Skor Tara {$result['score']} di bawah batas {$settings['qc_threshold']}. Nara merevisi skrip, revisi {$job->revision_count} dari {$max}.";

                    return;
                }

                $this->needsReview($job, "Skor kualitas Tara masih {$result['score']} setelah {$max} kali revisi otomatis. Hasil belum dikirim ke NOT.");

                return;

            case 'ari':
                $flags['klaim_perlu_cek'] = (int) ($result['flags']['klaim_perlu_cek'] ?? 0);
                $flags['temuan_sedang'] = (int) ($result['flags']['temuan_sedang'] ?? 0);
                $job->flags = $flags;

                if ($result['passed']) {
                    $this->deliver($job, null);

                    return;
                }

                if ($job->revision_count < $max) {
                    $job->revision_count++;
                    $flags['nara_feedback'] = $result['feedback'] ?? [];
                    $job->flags = $flags;
                    $job->next_agent = 'nara';
                    $job->status_message = "Ari menemukan masalah kepatuhan. Nara merevisi skrip, revisi {$job->revision_count} dari {$max}.";

                    return;
                }

                $this->needsReview($job, "Ari masih menemukan masalah setelah {$max} kali revisi otomatis. Hasil belum dikirim ke NOT.");

                return;
        }

        if ($stopHere) {
            $job->status = AiMarketingJob::PAUSED;
        }
    }

    private function needsReview(AiMarketingJob $job, string $message): void
    {
        $job->status = AiMarketingJob::NEEDS_REVIEW;
        $job->next_agent = null;
        $job->finished_at = now();
        $job->status_message = $message;

        $this->activity->record(
            null,
            'Tim AI Marketing',
            "Pekerjaan Tim AI Marketing #{$job->id} perlu dicek: {$this->headline($job)}",
            null,
            '/ai-marketing/jobs/'.$job->id,
            $job->creator,
        );
    }

    // ------------------------------------------------------------------
    // Lima agent
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function runRaka(AiMarketingJob $job, array $settings): array
    {
        $count = $this->contentCount($job);
        $ideas = max(3, min(5, $count + 2));
        $facts = $this->context->officialFacts($job->product);

        $payload = [
            'brief' => $this->briefForAi($job),
            'jumlah_ide' => $ideas,
            'profil_brand' => $this->config->brand(),
            'data_produk_resmi' => $facts['produk'],
            'data_crm' => $this->context->forRaka($job),
        ];

        $res = $this->call('raka', $job, $settings, "Data dalam JSON:\n".$this->json($payload)."\n\nBuat tepat {$ideas} ide konten.");

        $list = [];
        foreach (array_slice((array) ($res['data']['ide'] ?? []), 0, $ideas) as $i => $idea) {
            if (! is_array($idea) || trim((string) ($idea['judul'] ?? '')) === '') {
                continue;
            }
            $list[] = [
                'id' => 'I'.(count($list) + 1),
                'judul' => $this->text($idea['judul'] ?? '', 160),
                'angle' => $this->text($idea['angle'] ?? '', 400),
                'target_audiens' => $this->text($idea['target_audiens'] ?? '', 300),
                'format' => $this->text($idea['format'] ?? '', 80),
                'hook' => $this->text($idea['hook'] ?? '', 300),
                'klaim_utama' => $this->list($idea['klaim_utama'] ?? [], 3, 200),
                'alasan_data' => $this->text($idea['alasan_data'] ?? '', 400),
            ];
        }

        return [
            'passed' => $list !== [],
            'output' => ['ringkasan' => $this->text($res['data']['ringkasan'] ?? '', 600), 'ide' => $list],
            'tokens' => $res['tokens'],
            'model' => $res['model'],
            'calls' => 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function runCleo(AiMarketingJob $job, array $settings): array
    {
        $ideas = (array) ($job->latestStep('raka')?->output['ide'] ?? []);
        if ($ideas === []) {
            throw new RuntimeException('Hasil Raka tidak ditemukan. Jalankan ulang dari Raka.');
        }

        $facts = $this->context->officialFacts($job->product);
        $brand = $this->config->brand();
        $forbidden = [...$brand['kata_terlarang'], ...$facts['terlarang']];
        $calls = 0;
        $tokens = 0;
        $research = ['text' => '', 'sources' => []];

        $claims = [];
        foreach ($ideas as $idea) {
            foreach ((array) ($idea['klaim_utama'] ?? []) as $c) {
                $claims[] = (string) $c;
            }
        }
        $claims = array_values(array_unique(array_filter($claims)));

        if ($claims !== [] && $this->searchEnabled($settings)) {
            $productNames = collect($facts['produk'])->pluck('produk')->take(4)->implode(', ');
            $prompt = 'Cari sumber resmi untuk memeriksa klaim produk kosmetik berikut. Utamakan situs BPOM, jurnal ilmiah, situs resmi produsen bahan, dan situs resmi brand. '
                .'Untuk setiap klaim tulis satu kalimat: didukung, tidak didukung, atau tidak ditemukan, lalu sebut nama sumbernya. Jangan mengarang sumber. '
                ."\nProduk: {$productNames}"
                ."\nBahan utama: ".collect($facts['produk'])->pluck('bahan_utama')->filter(fn ($b) => $b !== 'belum diisi')->implode('; ')
                ."\nKlaim:\n".collect(array_slice($claims, 0, 10))->map(fn ($c, $i) => ($i + 1).'. '.$c)->implode("\n");

            $calls++;
            try {
                $research = $this->ai->research($prompt, 'ai_marketing.cleo_riset', $settings['models']['cleo'] ?: null, $job->created_by);
                $tokens += $research['tokens'];
            } catch (Throwable $e) {
                // Riset internet hanya pelengkap: Cleo tetap memeriksa dengan data resmi.
                Log::info('Tim AI Marketing: riset Google gagal, lanjut tanpa riset', ['job' => $job->id, 'error' => $e->getMessage()]);
            }
        }

        $payload = [
            'ide' => array_map(fn ($i) => ['id' => $i['id'], 'judul' => $i['judul'], 'klaim_utama' => $i['klaim_utama']], $ideas),
            'data_produk_resmi' => $facts['produk'],
            'data_klaim_resmi_tersedia' => $facts['ada_klaim_resmi'],
            'kata_terlarang_brand' => $brand['kata_terlarang'],
            'hasil_riset_internet' => $research['text'] !== '' ? mb_substr($research['text'], 0, 4000) : 'tidak ada riset',
            'judul_sumber_riset' => collect($research['sources'])->pluck('title')->all(),
        ];

        $res = $this->call('cleo', $job, $settings, "Data dalam JSON:\n".$this->json($payload)."\n\nPeriksa setiap klaim di setiap ide.");
        $calls++;
        $tokens += $res['tokens'];

        $ideaIds = array_column($ideas, 'id');
        $checked = [];
        foreach ((array) ($res['data']['klaim'] ?? []) as $row) {
            if (! is_array($row) || trim((string) ($row['klaim'] ?? '')) === '' || ! in_array((string) ($row['ide_id'] ?? ''), $ideaIds, true)) {
                continue;
            }
            $checked[] = $this->enforceClaim([
                'ide_id' => (string) $row['ide_id'],
                'klaim' => $this->text($row['klaim'], 200),
                'status' => in_array($row['status'] ?? '', ['valid', 'perlu_cek', 'ditolak'], true) ? $row['status'] : 'perlu_cek',
                'alasan' => $this->text($row['alasan'] ?? '', 400),
                'sumber' => $this->text($row['sumber'] ?? '', 300),
            ], $facts['ada_klaim_resmi'], $forbidden);
        }

        // Klaim yang terlewat tetap diperiksa sistem supaya tidak lolos tanpa cek.
        foreach ($ideas as $idea) {
            $has = collect($checked)->contains(fn ($c) => $c['ide_id'] === $idea['id']);
            if ($has) {
                continue;
            }
            foreach ((array) ($idea['klaim_utama'] ?? []) as $c) {
                $checked[] = $this->enforceClaim([
                    'ide_id' => $idea['id'],
                    'klaim' => (string) $c,
                    'status' => 'perlu_cek',
                    'alasan' => 'Belum diperiksa Cleo.',
                    'sumber' => 'tidak ada',
                ], $facts['ada_klaim_resmi'], $forbidden);
            }
        }

        $passed = [];
        $dropped = [];
        foreach ($ideas as $idea) {
            $rejected = collect($checked)->where('ide_id', $idea['id'])->where('status', 'ditolak')->values();
            if ($rejected->isEmpty()) {
                $passed[] = $idea['id'];
            } else {
                $dropped[] = [
                    'ide_id' => $idea['id'],
                    'judul' => $idea['judul'],
                    'alasan' => 'Klaim ditolak: '.$rejected->pluck('klaim')->implode('; '),
                ];
            }
        }

        return [
            'passed' => $passed !== [],
            'output' => [
                'ringkasan' => $this->text($res['data']['ringkasan'] ?? '', 600),
                'klaim' => $checked,
                'ide_lolos' => $passed,
                'ide_dibuang' => $dropped,
                'tanpa_data_resmi' => ! $facts['ada_klaim_resmi'],
                'riset' => mb_substr($research['text'], 0, 3000),
            ],
            'sources' => $research['sources'] ?: null,
            'tokens' => $tokens,
            'model' => $res['model'],
            'calls' => $calls,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function runNara(AiMarketingJob $job, array $settings): array
    {
        $raka = (array) ($job->latestStep('raka')?->output['ide'] ?? []);
        $cleo = $job->latestStep('cleo')?->output ?? [];
        $passedIds = (array) ($cleo['ide_lolos'] ?? []);
        $selected = array_slice(array_values(array_filter($raka, fn ($i) => in_array($i['id'] ?? '', $passedIds, true))), 0, $this->contentCount($job));

        if ($selected === []) {
            throw new RuntimeException('Tidak ada ide yang lolos pemeriksaan Cleo.');
        }

        $ids = array_column($selected, 'id');
        $claims = array_values(array_filter((array) ($cleo['klaim'] ?? []), fn ($c) => in_array($c['ide_id'] ?? '', $ids, true)));
        $feedback = array_values(array_filter(array_map('strval', (array) (($job->flags ?? [])['nara_feedback'] ?? []))));
        $previous = $feedback !== [] ? $job->latestStep('nara')?->output['konten'] ?? null : null;

        $payload = [
            'brief' => $this->briefForAi($job),
            'profil_brand' => $this->config->brand(),
            'ide' => $selected,
            'klaim_diperiksa_cleo' => $claims,
            'contoh_gaya_konten_disetujui' => $this->context->approvedLibrary($job->id, 2),
            'catatan_revisi' => $feedback,
            'draf_sebelumnya' => $previous,
        ];

        $instruction = $feedback !== []
            ? 'Perbaiki draf sebelumnya sesuai semua catatan revisi. Tetap satu konten untuk setiap ide.'
            : 'Tulis satu konten untuk setiap ide.';
        $res = $this->call('nara', $job, $settings, "Data dalam JSON:\n".$this->json($payload)."\n\n".$instruction);

        $content = [];
        foreach ((array) ($res['data']['konten'] ?? []) as $k) {
            if (! is_array($k) || trim((string) ($k['hook'] ?? '')) === '') {
                continue;
            }
            $ideaId = in_array((string) ($k['ide_id'] ?? ''), $ids, true) ? (string) $k['ide_id'] : ($ids[count($content)] ?? $ids[0]);
            $scenes = [];
            foreach (array_slice((array) ($k['adegan'] ?? []), 0, 12) as $s) {
                if (is_array($s)) {
                    $scenes[] = [
                        'waktu' => $this->text($s['waktu'] ?? '', 30),
                        'visual' => $this->text($s['visual'] ?? '', 400),
                        'naskah' => $this->text($s['naskah'] ?? '', 500),
                        'teks_layar' => $this->text($s['teks_layar'] ?? '', 160),
                    ];
                }
            }
            $content[] = [
                'ide_id' => $ideaId,
                'judul' => $this->text($k['judul'] ?? '', 160),
                'platform' => $this->text($k['platform'] ?? '', 60),
                'durasi_detik' => max(5, min(180, (int) ($k['durasi_detik'] ?? 30))),
                'hook' => $this->text($k['hook'], 300),
                'adegan' => $scenes,
                'cta' => $this->text($k['cta'] ?? '', 300),
                'caption' => $this->text($k['caption'] ?? '', 2200),
                'hashtag' => array_map(
                    fn (string $h): string => '#'.ltrim(str_replace(' ', '', $h), '#'),
                    $this->list($k['hashtag'] ?? [], 10, 60),
                ),
                'klaim_dipakai' => $this->list($k['klaim_dipakai'] ?? [], 8, 200),
            ];
        }

        if ($content === []) {
            throw new RuntimeException('Nara tidak menghasilkan skrip. Coba lagi.');
        }

        return [
            'passed' => true,
            'output' => ['ringkasan' => $this->text($res['data']['ringkasan'] ?? '', 600), 'konten' => array_slice($content, 0, count($ids))],
            'feedback_used' => $feedback !== [] ? mb_substr(implode("\n", $feedback), 0, 3000) : null,
            'tokens' => $res['tokens'],
            'model' => $res['model'],
            'calls' => 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function runTara(AiMarketingJob $job, array $settings): array
    {
        $content = (array) ($job->latestStep('nara')?->output['konten'] ?? []);
        if ($content === []) {
            throw new RuntimeException('Skrip Nara tidak ditemukan.');
        }

        $threshold = (int) $settings['qc_threshold'];
        $payload = [
            'brief' => $this->briefForAi($job),
            'profil_brand' => $this->config->brand(),
            'batas_lolos' => $threshold,
            'konten' => $content,
        ];

        $res = $this->call('tara', $job, $settings, "Data dalam JSON:\n".$this->json($payload)."\n\nNilai setiap konten.");

        $ids = array_column($content, 'ide_id');
        $rows = [];
        foreach ((array) ($res['data']['per_konten'] ?? []) as $r) {
            if (! is_array($r)) {
                continue;
            }
            $issues = [];
            foreach (array_slice((array) ($r['masalah'] ?? []), 0, 8) as $m) {
                if (is_array($m) && trim((string) ($m['masalah'] ?? '')) !== '') {
                    $issues[] = [
                        'bagian' => $this->text($m['bagian'] ?? '', 60),
                        'masalah' => $this->text($m['masalah'], 300),
                        'saran' => $this->text($m['saran'] ?? '', 300),
                    ];
                }
            }
            $rows[] = [
                'ide_id' => in_array((string) ($r['ide_id'] ?? ''), $ids, true) ? (string) $r['ide_id'] : ($ids[count($rows)] ?? '-'),
                'skor' => max(0, min(100, (int) ($r['skor'] ?? 0))),
                'kekuatan' => $this->list($r['kekuatan'] ?? [], 5, 200),
                'masalah' => $issues,
            ];
        }

        // Skor pekerjaan memakai skor konten terendah. Konten yang tidak dinilai dianggap belum siap.
        $score = $rows === [] ? 0 : min(array_column($rows, 'skor'));
        if (count($rows) < count($content)) {
            $score = max(0, min($score, $threshold - 1));
        }
        $passed = $score >= $threshold;

        $feedback = [];
        if (! $passed) {
            foreach ($rows as $r) {
                foreach ($r['masalah'] as $m) {
                    $feedback[] = "Tara, konten {$r['ide_id']} bagian {$m['bagian']}: {$m['masalah']} Saran: {$m['saran']}";
                }
            }
            if ($feedback === []) {
                $feedback[] = "Tara memberi skor {$score}, di bawah batas {$threshold}. Perkuat hook, alur, dan CTA.";
            }
        }

        return [
            'passed' => $passed,
            'score' => $score,
            'output' => [
                'ringkasan' => $this->text($res['data']['ringkasan'] ?? '', 600),
                'skor' => $score,
                'batas' => $threshold,
                'per_konten' => $rows,
            ],
            'feedback' => array_slice($feedback, 0, 12),
            'tokens' => $res['tokens'],
            'model' => $res['model'],
            'calls' => 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function runAri(AiMarketingJob $job, array $settings): array
    {
        $content = (array) ($job->latestStep('nara')?->output['konten'] ?? []);
        $cleo = (array) ($job->latestStep('cleo')?->output['klaim'] ?? []);
        if ($content === []) {
            throw new RuntimeException('Skrip Nara tidak ditemukan.');
        }

        $facts = $this->context->officialFacts($job->product);
        $brand = $this->config->brand();
        $forbidden = [...$brand['kata_terlarang'], ...$facts['terlarang']];

        // Pemeriksaan otomatis tanpa AI, per konten.
        $system = [];
        $usedNeedsCheck = [];
        foreach ($content as $k) {
            $text = implode("\n", [
                $k['judul'] ?? '', $k['hook'] ?? '', $k['cta'] ?? '', $k['caption'] ?? '',
                implode(' ', (array) ($k['hashtag'] ?? [])),
                ...array_map(fn ($s) => ($s['naskah'] ?? '').' '.($s['teks_layar'] ?? ''), (array) ($k['adegan'] ?? [])),
            ]);
            foreach ($this->guard->scan($text, $forbidden) as $f) {
                $system[] = [
                    'ide_id' => (string) ($k['ide_id'] ?? '-'),
                    'tingkat' => $f['level'],
                    'bagian' => 'Teks konten',
                    'temuan' => "Kata \"{$f['phrase']}\": {$f['reason']}",
                    'saran' => $f['level'] === 'tinggi'
                        ? 'Hapus atau ganti dengan kalimat yang tidak menjanjikan hasil dan tidak terdengar seperti obat.'
                        : 'Pakai hanya bila ada bukti resmi, atau ganti dengan kalimat yang lebih aman.',
                    'oleh' => 'sistem',
                ];
            }

            foreach ((array) ($k['klaim_dipakai'] ?? []) as $used) {
                foreach ($cleo as $c) {
                    if (! $this->sameClaim((string) $used, (string) ($c['klaim'] ?? ''))) {
                        continue;
                    }
                    if (($c['status'] ?? '') === 'ditolak') {
                        $system[] = [
                            'ide_id' => (string) ($k['ide_id'] ?? '-'),
                            'tingkat' => 'tinggi',
                            'bagian' => 'Klaim',
                            'temuan' => "Memakai klaim yang ditolak Cleo: {$c['klaim']}",
                            'saran' => 'Hapus klaim ini dari skrip dan caption.',
                            'oleh' => 'sistem',
                        ];
                    } elseif (($c['status'] ?? '') === 'perlu_cek') {
                        $usedNeedsCheck[$c['klaim']] = true;
                    }
                }
            }
        }

        $payload = [
            'konten' => $content,
            'catatan_cleo' => $cleo,
            'kata_terlarang_brand' => $brand['kata_terlarang'],
            'klaim_terlarang_produk' => $facts['terlarang'],
            'temuan_otomatis_sistem' => $system,
        ];

        $res = $this->call('ari', $job, $settings, "Data dalam JSON:\n".$this->json($payload)."\n\nLakukan audit akhir.");

        $ids = array_column($content, 'ide_id');
        $findings = [];
        foreach (array_slice((array) ($res['data']['temuan'] ?? []), 0, 15) as $t) {
            if (! is_array($t) || trim((string) ($t['temuan'] ?? '')) === '') {
                continue;
            }
            $findings[] = [
                'ide_id' => in_array((string) ($t['ide_id'] ?? ''), $ids, true) ? (string) $t['ide_id'] : '-',
                'tingkat' => in_array($t['tingkat'] ?? '', ['tinggi', 'sedang', 'rendah'], true) ? $t['tingkat'] : 'sedang',
                'bagian' => $this->text($t['bagian'] ?? '', 60),
                'temuan' => $this->text($t['temuan'], 400),
                'saran' => $this->text($t['saran'] ?? '', 300),
                'oleh' => 'ari',
            ];
        }
        $findings = [...$system, ...$findings];

        $high = collect($findings)->where('tingkat', 'tinggi')->count();
        $medium = collect($findings)->where('tingkat', 'sedang')->count();
        $passed = (bool) ($res['data']['lolos'] ?? false) && $high === 0;

        $feedback = [];
        if (! $passed) {
            foreach ($findings as $f) {
                if ($f['tingkat'] !== 'rendah') {
                    $feedback[] = "Ari, konten {$f['ide_id']} {$f['bagian']}: {$f['temuan']} Saran: {$f['saran']}";
                }
            }
            if ($feedback === []) {
                $feedback[] = 'Ari belum meloloskan skrip. Pastikan semua klaim sesuai catatan Cleo dan aturan iklan kosmetik.';
            }
        }

        return [
            'passed' => $passed,
            'output' => [
                'ringkasan' => $this->text($res['data']['ringkasan'] ?? '', 600),
                'lolos' => $passed,
                'temuan' => $findings,
                'klaim_perlu_cek_dipakai' => array_keys($usedNeedsCheck),
                'perlu_review_manusia' => $usedNeedsCheck !== [] || $medium > 0,
            ],
            'feedback' => array_slice($feedback, 0, 12),
            'flags' => ['klaim_perlu_cek' => count($usedNeedsCheck), 'temuan_sedang' => $medium],
            'tokens' => $res['tokens'],
            'model' => $res['model'],
            'calls' => 1,
        ];
    }

    // ------------------------------------------------------------------
    // Pembantu
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $settings
     * @return array{data: array<string, mixed>, tokens: int, model: string}
     */
    private function call(string $agent, AiMarketingJob $job, array $settings, string $prompt): array
    {
        return $this->ai->structured(
            AgentPrompts::system($agent, $this->config->brand(), (int) $settings['qc_threshold']),
            $prompt,
            AgentPrompts::schema($agent),
            'ai_marketing.'.$agent,
            AgentPrompts::maxTokens($agent, $this->contentCount($job)),
            $settings['models'][$agent] ?: null,
            $job->created_by,
        );
    }

    /**
     * @param  array<string, string>  $claim
     * @param  list<string>  $forbidden
     * @return array<string, string>
     */
    private function enforceClaim(array $claim, bool $hasOfficial, array $forbidden): array
    {
        $risks = $this->guard->scan($claim['klaim'], $forbidden);
        if (ClaimGuard::hasHigh($risks)) {
            $claim['status'] = 'ditolak';
            $claim['alasan'] = trim($claim['alasan'].' Sistem: '.collect($risks)->where('level', 'tinggi')->pluck('reason')->first());
        } elseif ($claim['status'] === 'valid' && ! $hasOfficial) {
            $claim['status'] = 'perlu_cek';
            $claim['alasan'] = trim('Belum ada data klaim resmi di CRM untuk dicocokkan. '.$claim['alasan']);
        }

        return $claim;
    }

    private function sameClaim(string $a, string $b): bool
    {
        $norm = fn (string $s): string => trim(preg_replace('/[^\p{L}\p{N}\s]+/u', '', mb_strtolower($s)) ?? '');
        $a = $norm($a);
        $b = $norm($b);
        if ($a === '' || $b === '') {
            return false;
        }

        return $a === $b || (mb_strlen($a) >= 8 && mb_strlen($b) >= 8 && (str_contains($a, $b) || str_contains($b, $a)));
    }

    /** @param  array<string, mixed>  $settings */
    private function searchEnabled(array $settings): bool
    {
        return (bool) $settings['cleo_search'] && $this->ai->provider() === 'gemini';
    }

    private function contentCount(AiMarketingJob $job): int
    {
        return max(1, min(3, (int) ($job->brief['jumlah_konten'] ?? 2)));
    }

    /** @return array<string, mixed> */
    private function briefForAi(AiMarketingJob $job): array
    {
        $brief = (array) $job->brief;

        return [
            'produk_fokus' => $brief['produk'] ?? 'Semua produk, pilih yang paling cocok',
            'tujuan' => self::GOALS[$brief['tujuan'] ?? ''] ?? 'Mendorong penjualan',
            'platform' => self::PLATFORMS[$brief['platform'] ?? ''] ?? 'TikTok',
            'jumlah_konten' => $this->contentCount($job),
            'catatan' => ($brief['catatan'] ?? '') !== '' ? $brief['catatan'] : 'tidak ada',
        ];
    }

    public function headline(AiMarketingJob $job): string
    {
        $first = trim((string) (($job->flags ?? [])['judul'] ?? ''));
        if ($first !== '') {
            return mb_substr($first, 0, 120);
        }

        $brief = (array) $job->brief;

        return ($brief['produk'] ?? 'Semua produk').' · '.(self::GOALS[$brief['tujuan'] ?? ''] ?? 'Konten');
    }

    /**
     * Kirim hasil akhir ke NOT sebagai tugas untuk penerima yang dipilih di brief.
     * $warning terisi bila hasil dikirim tanpa lolos pemeriksaan tim.
     */
    private function deliver(AiMarketingJob $job, ?User $actor, ?string $warning = null): void
    {
        $content = (array) ($job->latestStep('nara')?->output['konten'] ?? []);
        $tara = $job->latestStep('tara');
        $ari = $job->latestStep('ari');
        $recipient = $job->recipient;
        $creator = $job->creator;
        $today = now(self::TZ)->toDateString();
        $first = (string) ($content[0]['judul'] ?? 'Konten AI');
        $title = count($content) > 1
            ? 'Konten AI, '.count($content).' skrip: '.mb_substr($first, 0, 110)
            : 'Konten AI: '.mb_substr($first, 0, 130);

        $lines = ["Dari Tim AI Marketing, pekerjaan #{$job->id}. Skrip lengkap dan arahan gambar per adegan ada di tautan sumber tugas ini."];
        if ($warning !== null && $warning !== '') {
            $lines[] = '';
            $lines[] = 'PERHATIAN: dikirim tanpa lolos pemeriksaan tim. '.$warning;
        }
        $lines[] = '';
        foreach ($content as $i => $k) {
            $lines[] = ($i + 1).'. '.($k['judul'] ?? '-').' · '.($k['platform'] ?? '-').' · '.($k['durasi_detik'] ?? '-').' detik';
            $lines[] = 'Hook: '.($k['hook'] ?? '-');
            $lines[] = 'Ajakan: '.($k['cta'] ?? '-');
            if (trim((string) ($k['caption'] ?? '')) !== '') {
                $lines[] = 'Caption: '.$k['caption'];
            }
            if ((array) ($k['hashtag'] ?? []) !== []) {
                $lines[] = 'Hashtag: '.implode(' ', (array) $k['hashtag']);
            }
            $lines[] = '';
        }

        $check = array_values(array_map('strval', (array) ($ari?->output['klaim_perlu_cek_dipakai'] ?? [])));
        if ($check !== []) {
            $lines[] = 'Klaim yang perlu dicek sebelum tayang: '.implode('; ', $check);
        }
        $lines[] = 'Skor kualitas Tara: '.($tara?->score ?? '-').' dari 100. Audit Ari: '.($ari === null ? 'belum ada' : ($ari->passed ? 'lolos' : 'ada temuan')).'.';

        $task = DailyTask::query()->create([
            'created_by' => $creator?->id ?? $actor?->id,
            'assigned_to' => $recipient?->id,
            'title' => mb_substr($title, 0, 180),
            'description' => mb_substr(implode("\n", $lines), 0, 3000),
            'category' => 'konten_live',
            'priority' => TaskPriority::High->value,
            'status' => TaskStatus::Pending->value,
            'task_date' => $today,
            'start_date' => $today,
            'end_date' => $today,
            'source_path' => '/ai-marketing/jobs/'.$job->id,
            'source_label' => 'Tim AI Marketing',
        ]);

        $to = $recipient?->name ?? 'Semua Staf';
        $job->daily_task_id = $task->id;
        $job->status = AiMarketingJob::SENT;
        $job->next_agent = null;
        $job->finished_at = now();
        $job->status_message = match (true) {
            $warning !== null && $warning !== '' => "Dikirim ke NOT untuk {$to} dengan catatan perlu dicek.",
            $check !== [] => "Lolos audit Ari dan sudah dikirim ke NOT untuk {$to}. Ada klaim yang perlu dicek sebelum tayang.",
            default => "Lolos audit Ari dan sudah dikirim ke NOT untuk {$to}.",
        };

        $this->activity->record(
            $actor ?? $creator,
            'Tim AI Marketing',
            "Tugas konten baru dari Tim AI Marketing untuk {$to}: {$this->headline($job)}",
            null,
            '/tasks?task='.$task->id,
            $recipient,
            $recipient === null ? UserRole::Karyawan : null,
        );
    }

    /** @param  array<string, mixed>  $data */
    private function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function text(mixed $value, int $max): string
    {
        $text = trim(preg_replace('/[ \t]+/u', ' ', (string) (is_scalar($value) ? $value : '')) ?? '');

        return mb_substr(str_replace(' & ', ' dan ', $text), 0, $max);
    }

    /** @return list<string> */
    private function list(mixed $value, int $max, int $len): array
    {
        $out = [];
        foreach ((array) $value as $v) {
            $t = $this->text($v, $len);
            if ($t !== '') {
                $out[] = $t;
            }
        }

        return array_slice(array_values(array_unique($out)), 0, $max);
    }
}
