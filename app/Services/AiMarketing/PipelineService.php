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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        'konversi' => 'Objective: Conversion (Pembelian / Klik / ROAS)',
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

        $mode = ($input['mode'] ?? AiMarketingJob::MODE_IDE) === AiMarketingJob::MODE_VIDEO
            ? AiMarketingJob::MODE_VIDEO
            : AiMarketingJob::MODE_IDE;

        if ($mode === AiMarketingJob::MODE_VIDEO && $this->ai->provider() !== 'gemini') {
            throw new RuntimeException('Analisis video yang diupload membutuhkan Google Gemini API di Setelan API.');
        }

        $limit = $this->config->settings()['daily_jobs_per_user'];
        if ($this->todayCount($user) >= $limit) {
            throw new RuntimeException("Batas {$limit} pekerjaan per hari untuk akun Anda sudah tercapai. Minta Administrator menaikkan batas di Pengaturan Tim AI Marketing.");
        }

        $target = AgentRoster::isAgent($input['target'] ?? null) ? (string) $input['target'] : 'ari';
        $product = isset($input['product_id']) ? MasterSku::query()->find($input['product_id']) : null;
        $conversionEval = self::computeConversionEvaluation(is_array($input['kpi'] ?? null) ? $input['kpi'] : null);

        $brief = [
            'produk' => $product?->name,
            'tujuan' => array_key_exists((string) ($input['goal'] ?? ''), self::GOALS) ? $input['goal'] : 'penjualan',
            'platform' => array_key_exists((string) ($input['platform'] ?? ''), self::PLATFORMS) ? $input['platform'] : 'tiktok',
            'jumlah_konten' => max(1, min(3, (int) ($input['content_count'] ?? 2))),
            'catatan' => mb_substr(trim((string) ($input['notes'] ?? '')), 0, 1000),
        ];
        if ($conversionEval !== null) {
            $brief['kpi_conversion'] = $conversionEval;
        }

        $job = AiMarketingJob::query()->create([
            'created_by' => $user->id,
            'recipient_id' => isset($input['recipient_id']) ? (int) $input['recipient_id'] : null,
            'master_sku_id' => $product?->id,
            'brief' => $brief,
            'mode' => $mode,
            'video_path' => $input['video_path'] ?? null,
            'video_name' => isset($input['video_name']) ? mb_substr((string) $input['video_name'], 0, 191) : null,
            'video_mime' => $input['video_mime'] ?? null,
            'video_size' => isset($input['video_size']) ? (int) $input['video_size'] : null,
            'target_agent' => $target,
            'status' => AiMarketingJob::RUNNING,
            'next_agent' => 'raka',
            'status_message' => $mode === AiMarketingJob::MODE_VIDEO
                ? 'Raka sedang menonton dan membedah video yang diupload.'
                : 'Raka mulai mencari ide.',
        ]);

        $this->activity->record(
            $user,
            'Tim AI Marketing',
            "{$user->name} memulai ".($mode === AiMarketingJob::MODE_VIDEO ? 'analisis video ' : 'pekerjaan ').'Tim AI Marketing #'.$job->id.($product ? " untuk {$product->name}" : ''),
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
        DB::transaction(function () use ($job, $user): void {
            /** @var AiMarketingJob $locked */
            $locked = AiMarketingJob::query()->lockForUpdate()->findOrFail($job->id);
            if ($locked->status !== AiMarketingJob::NEEDS_REVIEW || $locked->daily_task_id !== null) {
                throw new RuntimeException('Pekerjaan ini tidak sedang perlu dicek atau sudah dikirim ke NOT.');
            }
            if ($locked->latestStep('nara') === null) {
                throw new RuntimeException('Belum ada skrip yang bisa dikirim ke NOT.');
            }

            $warning = (string) $locked->status_message;
            $this->remember($locked, $user, 'send', '');
            $this->deliver($locked, $user, $warning);
            $locked->save();
            $job->refresh();
        });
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
            } catch (VideoStillProcessing $e) {
                // Bukan kegagalan: pekerjaan tetap berjalan dan dicek lagi di putaran berikutnya.
                AiMarketingJob::query()->whereKey($job->id)->where('status', AiMarketingJob::RUNNING)
                    ->update(['status_message' => $e->getMessage()]);

                return false;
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
        $isVideo = $job->isVideoMode();
        $ideas = $isVideo ? max(1, min(3, $count)) : max(3, min(5, $count + 2));
        $facts = $this->context->officialFacts($job->product);

        $payload = [
            'mode' => $isVideo ? 'analisis_video_diupload' : 'ide_baru',
            'brief' => $this->briefForAi($job),
            'jumlah_ide' => $ideas,
            'profil_brand' => $this->config->brand(),
            'data_produk_resmi' => $facts['produk'],
            'data_crm' => $this->context->forRaka($job),
        ];

        $mediaParts = null;
        if ($isVideo) {
            $payload['nama_file_video'] = $job->video_name;
            $mediaParts = $this->ensureVideoMediaPart($job);
            $prompt = "Tonton video terlampir secara menyeluruh lalu analisis dan buat {$ideas} ide perbaikan.\nData dalam JSON:\n".$this->json($payload);
        } else {
            $prompt = "Data dalam JSON:\n".$this->json($payload)."\n\nBuat tepat {$ideas} ide konten.";
        }

        $res = $this->call('raka', $job, $settings, $prompt, $mediaParts);

        $list = [];
        foreach (array_slice((array) ($res['data']['ide'] ?? []), 0, $ideas) as $idea) {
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

        $output = ['ringkasan' => $this->text($res['data']['ringkasan'] ?? '', 600), 'ide' => $list];
        if ($isVideo) {
            $raw = (array) ($res['data']['analisis_video'] ?? []);
            $rawConv = is_array($raw['evaluasi_konversi'] ?? null) ? $raw['evaluasi_konversi'] : null;
            $output['analisis_video'] = [
                'ringkasan_isi' => $this->text($raw['ringkasan_isi'] ?? '', 1200),
                'skor_awal' => max(0, min(100, (int) ($raw['skor_awal'] ?? 0))),
                'hook_3_detik' => $this->text($raw['hook_3_detik'] ?? '', 600),
                'kualitas_produksi' => $this->text($raw['kualitas_produksi'] ?? '', 600),
                'kekuatan' => $this->list($raw['kekuatan'] ?? [], 6, 300),
                'kelemahan' => $this->list($raw['kelemahan'] ?? [], 8, 300),
                'saran_perbaikan' => $this->list($raw['saran_perbaikan'] ?? [], 8, 300),
                'klaim_terdeteksi' => $this->list($raw['klaim_terdeteksi'] ?? [], 10, 200),
                'evaluasi_konversi' => $rawConv !== null ? [
                    'tujuan_tindakan' => $this->text($rawConv['tujuan_tindakan'] ?? '', 300),
                    'skor_kesiapan_konversi' => max(0, min(100, (int) ($rawConv['skor_kesiapan_konversi'] ?? 0))),
                    'evaluasi_cta_dan_alur' => $this->text($rawConv['evaluasi_cta_dan_alur'] ?? '', 600),
                    'rekomendasi_kpi_konversi' => $this->list($rawConv['rekomendasi_kpi_konversi'] ?? [], 6, 300),
                ] : null,
            ];
        }

        return [
            'passed' => $list !== [],
            'output' => $output,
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
        $rakaOut = (array) ($job->latestStep('raka')?->output ?? []);
        $ideas = (array) ($rakaOut['ide'] ?? []);
        $videoClaims = $job->isVideoMode() ? array_values(array_filter(array_map('strval', (array) ($rakaOut['analisis_video']['klaim_terdeteksi'] ?? [])))) : [];
        if ($ideas === []) {
            throw new RuntimeException('Hasil Raka tidak ditemukan. Jalankan ulang dari Raka.');
        }

        $facts = $this->context->officialFacts($job->product);
        $brand = $this->config->brand();
        $forbidden = [...$brand['kata_terlarang'], ...$facts['terlarang']];
        $calls = 0;
        $tokens = 0;
        $research = ['text' => '', 'sources' => []];

        $claims = $videoClaims;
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
            ...($videoClaims !== [] ? ['klaim_di_video' => $videoClaims] : []),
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
        $allowedIds = $videoClaims !== [] ? [...$ideaIds, 'VIDEO'] : $ideaIds;
        $checked = [];
        foreach ((array) ($res['data']['klaim'] ?? []) as $row) {
            if (! is_array($row) || trim((string) ($row['klaim'] ?? '')) === '' || ! in_array((string) ($row['ide_id'] ?? ''), $allowedIds, true)) {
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

        // Klaim video yang terlewat tetap diperiksa sistem.
        if ($videoClaims !== [] && ! collect($checked)->contains(fn ($c) => $c['ide_id'] === 'VIDEO')) {
            foreach ($videoClaims as $vc) {
                $checked[] = $this->enforceClaim([
                    'ide_id' => 'VIDEO',
                    'klaim' => $vc,
                    'status' => 'perlu_cek',
                    'alasan' => 'Klaim terdeteksi di video yang diupload.',
                    'sumber' => 'tidak ada',
                ], $facts['ada_klaim_resmi'], $forbidden);
            }
        }

        // Klaim ide yang terlewat tetap diperiksa sistem supaya tidak lolos tanpa cek.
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
        $rakaOut = (array) ($job->latestStep('raka')?->output ?? []);
        $raka = (array) ($rakaOut['ide'] ?? []);
        $cleo = $job->latestStep('cleo')?->output ?? [];
        $passedIds = (array) ($cleo['ide_lolos'] ?? []);
        $selected = array_slice(array_values(array_filter($raka, fn ($i) => in_array($i['id'] ?? '', $passedIds, true))), 0, $this->contentCount($job));

        if ($selected === []) {
            throw new RuntimeException('Tidak ada ide yang lolos pemeriksaan Cleo.');
        }

        $ids = array_column($selected, 'id');
        $claims = array_values(array_filter((array) ($cleo['klaim'] ?? []), fn ($c) => in_array($c['ide_id'] ?? '', [...$ids, 'VIDEO'], true)));
        $feedback = array_values(array_filter(array_map('strval', (array) (($job->flags ?? [])['nara_feedback'] ?? []))));
        $previous = $feedback !== [] ? $job->latestStep('nara')?->output['konten'] ?? null : null;

        $payload = [
            'brief' => $this->briefForAi($job),
            'profil_brand' => $this->config->brand(),
            ...($job->isVideoMode() ? ['analisis_video_awal' => $rakaOut['analisis_video'] ?? null] : []),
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
            ...($job->isVideoMode() ? ['analisis_video_awal' => $job->latestStep('raka')?->output['analisis_video'] ?? null] : []),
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

        $videoAnalysis = $job->isVideoMode() ? ($job->latestStep('raka')?->output['analisis_video'] ?? null) : null;
        if (is_array($videoAnalysis)) {
            $spokenClaims = implode("\n", array_map('strval', (array) ($videoAnalysis['klaim_terdeteksi'] ?? [])));
            if ($spokenClaims !== '') {
                foreach ($this->guard->scan($spokenClaims, $forbidden) as $f) {
                    $system[] = [
                        'ide_id' => 'VIDEO',
                        'tingkat' => 'sedang',
                        'bagian' => 'Video yang diupload',
                        'temuan' => "Di video mentah terdapat frasa \"{$f['phrase']}\" ({$f['reason']})",
                        'saran' => 'Wajib potong atau bisukan ucapan/teks layar tersebut pada video sebelum tayang; gunakan naskah revisi Nara.',
                        'oleh' => 'sistem',
                    ];
                }
            }
        }

        $payload = [
            ...($videoAnalysis !== null ? ['analisis_video_awal' => $videoAnalysis] : []),
            'konten' => $content,
            'catatan_cleo' => $cleo,
            'kata_terlarang_brand' => $brand['kata_terlarang'],
            'klaim_terlarang_produk' => $facts['terlarang'],
            'temuan_otomatis_sistem' => $system,
        ];

        $res = $this->call('ari', $job, $settings, "Data dalam JSON:\n".$this->json($payload)."\n\nLakukan audit akhir.");

        $ids = [...array_column($content, 'ide_id'), ...($videoAnalysis !== null ? ['VIDEO'] : [])];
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
     * @param  list<array<string, mixed>>|null  $mediaParts
     * @return array{data: array<string, mixed>, tokens: int, model: string}
     */
    private function call(string $agent, AiMarketingJob $job, array $settings, string $prompt, ?array $mediaParts = null): array
    {
        $mode = $job->isVideoMode() ? AiMarketingJob::MODE_VIDEO : AiMarketingJob::MODE_IDE;

        return $this->ai->structured(
            AgentPrompts::system($agent, $this->config->brand(), (int) $settings['qc_threshold'], $mode),
            $prompt,
            AgentPrompts::schema($agent, $mode),
            'ai_marketing.'.$agent,
            AgentPrompts::maxTokens($agent, $this->contentCount($job), $mode),
            $settings['models'][$agent] ?: null,
            $job->created_by,
            $mediaParts,
        );
    }

    /**
     * Video dikirim ke Gemini sekali saja. Bila Gemini masih memproses, nama file disimpan
     * dan pekerjaan menunggu; putaran berikutnya hanya mengecek status, tidak mengunggah ulang.
     *
     * @return list<array<string, mixed>>
     */
    private function ensureVideoMediaPart(AiMarketingJob $job): array
    {
        if (! $job->video_path) {
            throw new RuntimeException('Video untuk dianalisis tidak ditemukan.');
        }

        $expires = $job->gemini_file_expires_at;
        $fresh = $expires !== null && $expires->gt(now()->addMinutes(5));
        $part = fn (string $mime, string $uri): array => [['fileData' => ['mimeType' => $mime, 'fileUri' => $uri]]];

        if ($fresh && $job->gemini_file_uri) {
            return $part($job->video_mime ?: 'video/mp4', $job->gemini_file_uri);
        }

        // Sudah terkirim dan sedang diproses: cek statusnya saja.
        if ($fresh && $job->gemini_file_name) {
            $state = $this->ai->geminiFileState($job->gemini_file_name);
            if ($state['state'] === 'ACTIVE' && $state['uri'] !== '') {
                $job->forceFill(['gemini_file_uri' => $state['uri']])->save();

                return $part($state['mimeType'] ?: ($job->video_mime ?: 'video/mp4'), $state['uri']);
            }
            if ($state['state'] === 'PROCESSING') {
                throw new VideoStillProcessing('Gemini masih memproses video. Dilanjutkan otomatis dalam 1 menit.');
            }
            $job->forceFill(['gemini_file_uri' => null, 'gemini_file_name' => null, 'gemini_file_expires_at' => null])->save();
            if ($state['state'] === 'FAILED') {
                throw new RuntimeException('Gemini gagal memproses video. Coba unggah ulang dengan format MP4 H.264.');
            }
        }

        $uploaded = $this->ai->uploadGeminiFile(
            $job->video_path,
            (string) ($job->video_mime ?: 'video/mp4'),
            $job->video_name,
        );

        $active = $uploaded['state'] === 'ACTIVE';
        $job->forceFill([
            'gemini_file_uri' => $active ? $uploaded['uri'] : null,
            'gemini_file_name' => $uploaded['name'],
            'gemini_file_expires_at' => $uploaded['expiresAt'] ? Carbon::parse($uploaded['expiresAt']) : now()->addHours(47),
        ])->save();

        if (! $active) {
            throw new VideoStillProcessing('Video sudah terkirim, Gemini masih memprosesnya. Dilanjutkan otomatis dalam 1 menit.');
        }

        return $part($uploaded['mimeType'], $uploaded['uri']);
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

    /**
     * Hitung KPI & status Evaluasi Social Media Objective: Conversion dari input mentah opsional.
     *
     * @param  array<string, mixed>|null  $raw
     * @return array<string, mixed>|null
     */
    public static function computeConversionEvaluation(?array $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $intVal = static function (string $key) use ($raw): ?int {
            if (! array_key_exists($key, $raw) || $raw[$key] === null || $raw[$key] === '') {
                return null;
            }

            return max(0, (int) round((float) $raw[$key]));
        };
        $floatVal = static function (string $key) use ($raw): ?float {
            if (! array_key_exists($key, $raw) || $raw[$key] === null || $raw[$key] === '') {
                return null;
            }

            return max(0.0, (float) $raw[$key]);
        };

        $impressions = $intVal('impressions');
        $linkClicks = $intVal('link_clicks');
        $lpv = $intVal('landing_page_views');
        $conversions = $intVal('conversions');
        $adSpend = $intVal('ad_spend');
        $revenue = $intVal('revenue');

        if (
            $impressions === null
            && $linkClicks === null
            && $lpv === null
            && $conversions === null
            && $adSpend === null
            && $revenue === null
        ) {
            return null;
        }

        $targetLinkClicks = $intVal('target_link_clicks') ?? 1500;
        $targetConversions = $intVal('target_conversions') ?? 100;
        $targetCvr = round($floatVal('target_cvr') ?? 5.0, 1);
        $targetCpa = $intVal('target_cpa') ?? 30000;
        $targetRoas = round($floatVal('target_roas') ?? 3.0, 1);

        $cvr = ($linkClicks !== null && $linkClicks > 0 && $conversions !== null)
            ? round(($conversions / $linkClicks) * 100, 1)
            : null;
        $cpa = ($conversions !== null && $conversions > 0 && $adSpend !== null)
            ? (int) round($adSpend / $conversions)
            : null;
        $roas = ($adSpend !== null && $adSpend > 0 && $revenue !== null)
            ? round($revenue / $adSpend, 1)
            : null;
        $ctr = ($impressions !== null && $impressions > 0 && $linkClicks !== null)
            ? round(($linkClicks / $impressions) * 100, 2)
            : null;

        $fmtInt = static fn (int $n): string => number_format($n, 0, ',', '.');
        $fmtDec = static fn (float $n, int $dec = 1): string => rtrim(rtrim(number_format($n, $dec, ',', '.'), '0'), ',');

        $rows = [
            [
                'key' => 'link_clicks',
                'kpi' => 'Link Clicks',
                'hasil' => $linkClicks !== null ? $fmtInt($linkClicks) : '-',
                'target' => '≥ '.$fmtInt($targetLinkClicks),
                'evaluasi' => $linkClicks === null ? 'Belum diisi' : ($linkClicks >= $targetLinkClicks ? 'Tercapai' : 'Perlu Optimasi'),
                'tone' => $linkClicks === null ? 'neutral' : ($linkClicks >= $targetLinkClicks ? 'ok' : 'warn'),
                'rumus' => 'Jumlah klik pada link di bio, caption, CTA, atau iklan',
            ],
            [
                'key' => 'landing_page_views',
                'kpi' => 'Landing Page Views',
                'hasil' => $lpv !== null ? $fmtInt($lpv).' kunjungan' : '-',
                'target' => $linkClicks !== null && $linkClicks > 0 ? '≥ '.$fmtInt((int) round($linkClicks * 0.7)) : 'Selaras klik',
                'evaluasi' => $lpv === null ? 'Belum diisi' : ($linkClicks !== null && $linkClicks > 0 && $lpv >= (int) round($linkClicks * 0.7) ? 'Tercapai' : ($linkClicks !== null && $linkClicks > 0 ? 'Perlu Optimasi' : 'Tercatat')),
                'tone' => $lpv === null ? 'neutral' : ($linkClicks !== null && $linkClicks > 0 && $lpv < (int) round($linkClicks * 0.7) ? 'warn' : 'ok'),
                'rumus' => 'Jumlah kunjungan ke halaman tujuan (landing page)',
            ],
            [
                'key' => 'conversions',
                'kpi' => 'Conversion',
                'hasil' => $conversions !== null ? $fmtInt($conversions) : '-',
                'target' => '≥ '.$fmtInt($targetConversions),
                'evaluasi' => $conversions === null ? 'Belum diisi' : ($conversions >= $targetConversions ? 'Tercapai' : 'Perlu Optimasi'),
                'tone' => $conversions === null ? 'neutral' : ($conversions >= $targetConversions ? 'ok' : 'warn'),
                'rumus' => 'Jumlah tindakan sesuai tujuan (pembelian, registrasi, pemesanan)',
            ],
            [
                'key' => 'cvr',
                'kpi' => 'CVR',
                'hasil' => $cvr !== null ? $fmtDec($cvr, 1).'%' : '-',
                'target' => '≥ '.$fmtDec($targetCvr, 1).'%',
                'evaluasi' => $cvr === null ? 'Belum diisi' : ($cvr >= $targetCvr ? 'Tercapai' : 'Perlu Optimasi'),
                'tone' => $cvr === null ? 'neutral' : ($cvr >= $targetCvr ? 'ok' : 'warn'),
                'rumus' => '(Conversion ÷ Total Link Clicks) × 100%',
            ],
            [
                'key' => 'cpa',
                'kpi' => 'CPA',
                'hasil' => $cpa !== null ? 'Rp '.$fmtInt($cpa) : '-',
                'target' => '≤ Rp '.$fmtInt($targetCpa),
                'evaluasi' => $cpa === null ? 'Belum diisi' : ($cpa <= $targetCpa ? 'Sesuai' : 'Perlu Optimasi'),
                'tone' => $cpa === null ? 'neutral' : ($cpa <= $targetCpa ? 'ok' : 'warn'),
                'rumus' => 'Total Biaya Iklan ÷ Conversion',
            ],
            [
                'key' => 'roas',
                'kpi' => 'ROAS',
                'hasil' => $roas !== null ? $fmtDec($roas, 1) : '-',
                'target' => '≥ '.$fmtDec($targetRoas, 1),
                'evaluasi' => $roas === null ? 'Belum diisi' : ($roas >= $targetRoas ? 'Tercapai' : 'Perlu Optimasi'),
                'tone' => $roas === null ? 'neutral' : ($roas >= $targetRoas ? 'ok' : 'warn'),
                'rumus' => 'Total Pendapatan ÷ Total Biaya Iklan',
            ],
            [
                'key' => 'ctr',
                'kpi' => 'CTR',
                'hasil' => $ctr !== null ? $fmtDec($ctr, 2).'%' : '-',
                'target' => '≥ 1,0%',
                'evaluasi' => $ctr === null ? 'Belum diisi' : ($ctr >= 1.0 ? 'Tercapai' : 'Perlu Optimasi'),
                'tone' => $ctr === null ? 'neutral' : ($ctr >= 1.0 ? 'ok' : 'warn'),
                'rumus' => '(Link Clicks ÷ Impressions) × 100%',
            ],
        ];

        $filledParts = array_values(array_filter(array_map(
            static fn (array $r): ?string => $r['hasil'] !== '-' ? "{$r['kpi']}: {$r['hasil']} (Target {$r['target']} -> {$r['evaluasi']})" : null,
            $rows,
        )));

        return [
            'inputs' => [
                'impressions' => $impressions,
                'link_clicks' => $linkClicks,
                'landing_page_views' => $lpv,
                'conversions' => $conversions,
                'ad_spend' => $adSpend,
                'revenue' => $revenue,
            ],
            'targets' => [
                'target_link_clicks' => $targetLinkClicks,
                'target_conversions' => $targetConversions,
                'target_cvr' => $targetCvr,
                'target_cpa' => $targetCpa,
                'target_roas' => $targetRoas,
            ],
            'metrics' => [
                'cvr' => $cvr,
                'cpa' => $cpa,
                'roas' => $roas,
                'ctr' => $ctr,
            ],
            'rows' => $rows,
            'summary_text' => implode('; ', $filledParts),
        ];
    }

    /** @return array<string, mixed> */
    private function briefForAi(AiMarketingJob $job): array
    {
        $brief = (array) $job->brief;

        $data = [
            'produk_fokus' => $brief['produk'] ?? 'Semua produk, pilih yang paling cocok',
            'tujuan' => self::GOALS[$brief['tujuan'] ?? ''] ?? 'Mendorong penjualan',
            'platform' => self::PLATFORMS[$brief['platform'] ?? ''] ?? 'TikTok',
            'jumlah_konten' => $this->contentCount($job),
            'catatan' => ($brief['catatan'] ?? '') !== '' ? $brief['catatan'] : 'tidak ada',
        ];
        if (is_array($brief['kpi_conversion'] ?? null)) {
            $data['evaluasi_kpi_conversion'] = [
                'ringkasan' => $brief['kpi_conversion']['summary_text'] ?? '',
                'inputs' => $brief['kpi_conversion']['inputs'] ?? [],
                'metrics' => $brief['kpi_conversion']['metrics'] ?? [],
                'targets' => $brief['kpi_conversion']['targets'] ?? [],
            ];
        }

        return $data;
    }

    public function headline(AiMarketingJob $job): string
    {
        $first = trim((string) (($job->flags ?? [])['judul'] ?? ''));
        if ($first !== '') {
            return mb_substr($first, 0, 120);
        }

        if ($job->isVideoMode()) {
            return 'Analisis Video: '.mb_substr((string) ($job->video_name ?: ($job->brief['produk'] ?? 'Konten')), 0, 100);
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
        $rakaVideo = $job->isVideoMode() ? ($job->latestStep('raka')?->output['analisis_video'] ?? null) : null;
        $tara = $job->latestStep('tara');
        $ari = $job->latestStep('ari');
        $recipient = $job->recipient;
        $creator = $job->creator;
        $today = now(self::TZ)->toDateString();
        $first = (string) ($content[0]['judul'] ?? 'Konten AI');
        $prefix = $job->isVideoMode() ? 'Analisis Video' : 'Konten AI';
        $title = count($content) > 1
            ? "{$prefix}, ".count($content).' skrip: '.mb_substr($first, 0, 110)
            : "{$prefix}: ".mb_substr($first, 0, 130);

        $lines = ["Dari Tim AI Marketing, pekerjaan #{$job->id}. Hasil lengkap dan arahan gambar per adegan ada di tautan sumber tugas ini."];
        if (is_array($rakaVideo)) {
            $lines[] = '';
            $convNote = is_array($rakaVideo['evaluasi_konversi'] ?? null)
                ? ' Skor konversi: '.($rakaVideo['evaluasi_konversi']['skor_kesiapan_konversi'] ?? '-').'/100.'
                : '';
            $lines[] = 'Skor video awal: '.($rakaVideo['skor_awal'] ?? '-').'/100.'.$convNote.' Hook 3 detik: '.mb_substr((string) ($rakaVideo['hook_3_detik'] ?? '-'), 0, 220);
            $fixes = array_slice((array) ($rakaVideo['saran_perbaikan'] ?? []), 0, 3);
            if ($fixes !== []) {
                $lines[] = 'Perbaikan video utama: '.implode('; ', $fixes);
            }
        }
        $kpiConv = is_array(($job->brief ?? [])['kpi_conversion'] ?? null) ? ($job->brief['kpi_conversion']['summary_text'] ?? '') : '';
        if ($kpiConv !== '') {
            // Isolasi finansial: angka CPA/ROAS/Rupiah hanya disertakan bila penerima khusus Owner.
            $recipientCanSeeMoney = $recipient !== null && $recipient->canViewFinancialReports();
            $safeKpi = $recipientCanSeeMoney
                ? (string) $kpiConv
                : trim((string) preg_replace('/\b(Rp|IDR)\s?-?[\d.,]+(\s?(jt|juta|rb|ribu|miliar|m)\b)?/iu', '(khusus Owner)', preg_replace('/\b(CPA|ROAS|GMV|Omzet|Revenue|Spend)\s*[:=]?\s*[^,;.\n]+/iu', '$1: (khusus Owner)', (string) $kpiConv)));
            if ($safeKpi !== '') {
                $lines[] = '';
                $lines[] = 'Evaluasi KPI Conversion: '.mb_substr($safeKpi, 0, 400);
            }
        }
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
        $videoNotes = collect((array) ($ari?->output['temuan'] ?? []))
            ->where('ide_id', 'VIDEO')
            ->pluck('temuan')
            ->filter()
            ->values()
            ->all();
        if ($videoNotes !== []) {
            $lines[] = 'Perhatian di video mentah (wajib dipotong/diubah sebelum tayang): '.implode('; ', $videoNotes);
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
