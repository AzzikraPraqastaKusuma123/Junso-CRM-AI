<?php

namespace App\Services\AiMarketing;

use App\Enums\UserRole;
use App\Models\AiMarketingJob;
use App\Models\AiMarketingStep;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Mengubah pekerjaan menjadi data layar yang mudah dibaca:
 * status berbahasa sehari-hari, timeline agent, dan ringkasan tiap hasil.
 */
final class JobPresenter
{
    /** @var array<string, array{0: string, 1: string}> */
    public const STATUS = [
        AiMarketingJob::RUNNING => ['Sedang dikerjakan', 'info'],
        AiMarketingJob::PAUSED => ['Berhenti sesuai pilihan', 'neutral'],
        AiMarketingJob::NEEDS_REVIEW => ['Perlu dicek', 'warning'],
        AiMarketingJob::SENT => ['Terkirim ke NOT', 'success'],
        AiMarketingJob::FAILED => ['Gagal', 'danger'],
        AiMarketingJob::STOPPED => ['Dihentikan', 'neutral'],
    ];

    public function __construct(private readonly AiMarketingConfig $config) {}

    /**
     * Ringkasan untuk daftar pekerjaan.
     *
     * @return array<string, mixed>
     */
    public function summary(AiMarketingJob $job): array
    {
        $steps = $job->relationLoaded('steps') ? $job->steps : $job->steps()->get();
        [$label, $tone] = self::STATUS[$job->status] ?? [$job->status, 'neutral'];
        $brief = (array) $job->brief;

        return [
            'id' => $job->id,
            'title' => $this->headline($job),
            'mode' => $job->mode ?? AiMarketingJob::MODE_IDE,
            'video_name' => $job->video_name,
            'video_size' => $job->video_size,
            'video_url' => $job->isVideoMode() && $job->video_path !== null
                ? route('ai-marketing.video', $job)
                : null,
            'status' => $job->status,
            'status_label' => $label,
            'status_tone' => $tone,
            'status_message' => $job->status_message,
            'product' => $job->product?->name ?? $brief['produk'] ?? null,
            'goal' => PipelineService::GOALS[$brief['tujuan'] ?? ''] ?? null,
            'platform' => PipelineService::PLATFORMS[$brief['platform'] ?? ''] ?? null,
            'target_agent' => $job->target_agent,
            'next_agent' => $job->next_agent,
            'creator' => $job->creator?->name,
            'recipient' => $this->recipient($job),
            'created_at' => $job->created_at?->toIso8601String(),
            'updated_at' => $job->updated_at?->toIso8601String(),
            'flags' => [
                'klaim_perlu_cek' => (int) (($job->flags ?? [])['klaim_perlu_cek'] ?? 0),
                'temuan_sedang' => (int) (($job->flags ?? [])['temuan_sedang'] ?? 0),
            ],
            'timeline' => $this->timeline($job, $steps, false),
            // Penghubung ke Studio Editor AI: jumlah skrip siap produksi dan posisi produksinya.
            'konten_count' => $this->kontenCount($job, $steps),
            'produksi' => (object) (array) (((array) ($job->flags ?? []))['produksi'] ?? []),
        ];
    }

    /**
     * Jumlah skrip Nara yang siap diproduksi. Daftar pekerjaan memuat langkah tanpa kolom output
     * supaya ringan, jadi output hanya diambil untuk pekerjaan yang sudah terkirim.
     */
    private function kontenCount(AiMarketingJob $job, Collection $steps): int
    {
        if ($job->status !== AiMarketingJob::SENT) {
            return 0;
        }
        $nara = $steps->where('agent', 'nara')->where('status', 'done')->sortByDesc('id')->first();
        if ($nara === null) {
            return 0;
        }
        $output = array_key_exists('output', $nara->getAttributes())
            ? $nara->output
            : AiMarketingStep::query()->whereKey($nara->id)->value('output');
        if (is_string($output)) {
            $output = json_decode($output, true);
        }

        return count((array) (((array) $output)['konten'] ?? []));
    }

    /**
     * Detail lengkap untuk halaman satu pekerjaan.
     *
     * @return array<string, mixed>
     */
    public function detail(AiMarketingJob $job, ?User $viewer): array
    {
        $steps = $job->relationLoaded('steps') ? $job->steps : $job->steps()->get();
        $brief = (array) $job->brief;
        $settings = $this->config->settings();
        $canControl = $viewer !== null && AiMarketingAccess::canControl($viewer, $job);

        return [
            ...$this->summary($job),
            'brief' => [
                'produk' => $brief['produk'] ?? null,
                'tujuan' => PipelineService::GOALS[$brief['tujuan'] ?? ''] ?? '-',
                'platform' => PipelineService::PLATFORMS[$brief['platform'] ?? ''] ?? '-',
                'jumlah_konten' => (int) ($brief['jumlah_konten'] ?? 1),
                'catatan' => (string) ($brief['catatan'] ?? ''),
                'kpi_conversion' => is_array($brief['kpi_conversion'] ?? null) ? $brief['kpi_conversion'] : null,
            ],
            'revision_count' => (int) $job->revision_count,
            'max_revisions' => $settings['max_revisions'],
            'human_revisions' => (int) $job->human_revisions,
            'ai_calls' => (int) $job->ai_calls,
            'max_calls' => $this->config->maxCalls((int) $job->human_revisions),
            'total_tokens' => (int) $job->total_tokens,
            'threshold' => $settings['qc_threshold'],
            'actions' => array_values((array) ($job->decisions ?? [])),
            'task_id' => $job->daily_task_id,
            'finished_at' => $job->finished_at?->toIso8601String(),
            'timeline' => $this->timeline($job, $steps, true),
            'steps' => $steps->map(fn (AiMarketingStep $s): array => [
                'id' => $s->id,
                'agent' => $s->agent,
                'round' => $s->round,
                'attempt' => $s->attempt,
                'status' => $s->status,
                'passed' => $s->passed,
                'score' => $s->score,
                'output' => $s->output,
                'sources' => $s->sources ?? [],
                'feedback' => $s->feedback,
                'model' => $s->model,
                'tokens' => $s->tokens,
                'duration_ms' => $s->duration_ms,
                'error' => $s->error,
                'created_at' => $s->created_at?->toIso8601String(),
            ])->values()->all(),
            'can' => [
                'revise' => $canControl && $job->status === AiMarketingJob::NEEDS_REVIEW && $steps->contains('agent', 'nara'),
                'send' => $canControl && $job->status === AiMarketingJob::NEEDS_REVIEW && $steps->contains('agent', 'nara'),
                'continue' => $canControl && $job->status === AiMarketingJob::PAUSED,
                'retry' => $canControl && $job->status === AiMarketingJob::FAILED,
                'stop' => $canControl && in_array($job->status, [AiMarketingJob::RUNNING, AiMarketingJob::PAUSED, AiMarketingJob::FAILED, AiMarketingJob::NEEDS_REVIEW], true),
                // Siapa pun yang boleh melihat ikut menggerakkan; kunci mencegah kerja ganda.
                'drive' => $viewer !== null && AiMarketingAccess::canView($viewer, $job) && $job->status === AiMarketingJob::RUNNING,
            ],
        ];
    }

    /**
     * Posisi setiap agent: done, returned, running, failed, waiting, atau skipped.
     *
     * @param  Collection<int, AiMarketingStep>  $steps
     * @return list<array<string, mixed>>
     */
    public function timeline(AiMarketingJob $job, Collection $steps, bool $withSummary): array
    {
        $running = $job->status === AiMarketingJob::RUNNING;
        $targetIdx = AgentRoster::index($job->target_agent);
        $nextIdx = $job->next_agent !== null ? AgentRoster::index($job->next_agent) : -1;
        $out = [];

        foreach (AgentRoster::ORDER as $i => $agent) {
            $mine = $steps->where('agent', $agent)->sortBy('id');
            $last = $mine->last();
            $lastDone = $mine->where('status', 'done')->last();

            $state = match (true) {
                $running && $job->next_agent === $agent => 'running',
                $job->status === AiMarketingJob::FAILED && $job->next_agent === $agent && $last?->status === 'failed' => 'failed',
                $running && $nextIdx >= 0 && $i > $nextIdx && $i <= $targetIdx => 'waiting',
                $lastDone !== null => $lastDone->passed === false ? 'returned' : 'done',
                $i > $targetIdx => 'skipped',
                default => 'waiting',
            };

            $out[] = [
                'key' => $agent,
                'name' => AgentRoster::name($agent),
                'state' => $state,
                'summary' => $withSummary && $lastDone !== null ? $this->stepSummary($agent, $lastDone) : null,
                'attempts' => $mine->where('status', 'done')->where('round', $job->human_revisions)->count(),
            ];
        }

        // Langkah terakhir bukan AI: hasil masuk ke NOT untuk penerima pilihan.
        $out[] = [
            'key' => 'not',
            'name' => $job->recipient?->name ?? 'Semua Staf',
            'state' => match ($job->status) {
                AiMarketingJob::SENT => 'done',
                AiMarketingJob::NEEDS_REVIEW => 'review',
                default => 'idle',
            },
            'summary' => match ($job->status) {
                AiMarketingJob::SENT => 'Terkirim ke NOT',
                AiMarketingJob::NEEDS_REVIEW => 'Perlu dicek',
                default => null,
            },
            'attempts' => 0,
            'person' => $this->recipient($job),
        ];

        return $out;
    }

    /** @return array<string, mixed> */
    public function recipient(AiMarketingJob $job): array
    {
        $user = $job->recipient;
        if ($user === null) {
            return ['id' => null, 'name' => 'Semua Staf', 'avatar_url' => null, 'avatar_preset' => null, 'variant' => 'team'];
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'avatar_url' => $user->avatarUrl(),
            'avatar_preset' => $user->resolvedAvatarPreset(),
            'variant' => $user->userRole() === UserRole::Owner ? 'owner' : 'karyawan',
        ];
    }

    public function headline(AiMarketingJob $job): string
    {
        $title = trim((string) (($job->flags ?? [])['judul'] ?? ''));
        if ($title !== '') {
            return $title;
        }

        if ($job->isVideoMode()) {
            return 'Analisis Video: '.($job->video_name ?: ($job->brief['produk'] ?? 'Konten'));
        }

        $brief = (array) $job->brief;

        return ($brief['produk'] ?? 'Semua produk').' · '.(PipelineService::GOALS[$brief['tujuan'] ?? ''] ?? 'Konten');
    }

    private function stepSummary(string $agent, AiMarketingStep $step): string
    {
        $out = (array) ($step->output ?? []);

        return match ($agent) {
            'raka' => isset($out['analisis_video']['skor_awal'])
                ? 'Skor video '.((int) $out['analisis_video']['skor_awal']).' · '.count((array) ($out['ide'] ?? [])).' ide perbaikan'
                : count((array) ($out['ide'] ?? [])).' ide',
            'cleo' => collect([
                'valid' => 'valid',
                'perlu_cek' => 'perlu cek',
                'ditolak' => 'ditolak',
            ])->map(fn ($label, $status) => ($n = collect((array) ($out['klaim'] ?? []))->where('status', $status)->count()) > 0 ? "{$n} {$label}" : null)
                ->filter()->implode(' · ') ?: 'Tanpa klaim',
            'nara' => count((array) ($out['konten'] ?? [])).' skrip'.($step->attempt > 1 ? ' · versi '.$step->attempt : ''),
            'tara' => 'Skor '.($step->score ?? 0),
            'ari' => $step->passed ? 'Lolos' : 'Ada temuan',
            default => '',
        };
    }
}
