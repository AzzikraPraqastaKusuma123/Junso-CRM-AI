<?php

namespace App\Console\Commands;

use App\Models\AiMarketingJob;
use App\Services\AiMarketing\PipelineService;
use Illuminate\Console\Command;

/**
 * Melanjutkan pekerjaan Tim AI Marketing yang halamannya sedang tidak dibuka.
 * Pekerjaan yang baru diproses halaman dilewati supaya tidak berebut.
 */
class RunAiMarketingJobsCommand extends Command
{
    protected $signature = 'crm:ai-marketing-run {--seconds=50 : Batas waktu satu kali jalan}';

    protected $description = 'Menjalankan langkah Tim AI Marketing yang masih berjalan.';

    public function handle(PipelineService $pipeline): int
    {
        $deadline = microtime(true) + max(5, (int) $this->option('seconds'));
        $done = 0;
        // Pekerjaan yang sudah dilanjutkan perintah ini boleh diteruskan tanpa menunggu jeda.
        $mine = [];

        while (microtime(true) < $deadline) {
            $jobs = AiMarketingJob::query()
                ->where('status', AiMarketingJob::RUNNING)
                ->where(fn ($q) => $q->where('updated_at', '<=', now()->subSeconds(20))->orWhereIn('id', $mine))
                ->orderBy('updated_at')
                ->limit(5)
                ->get();

            $progressed = false;
            foreach ($jobs as $job) {
                if (microtime(true) >= $deadline) {
                    break;
                }
                if ($pipeline->advance($job)) {
                    $progressed = true;
                    $done++;
                    $mine[$job->id] = $job->id;
                }
            }

            if (! $progressed) {
                break;
            }
        }

        if ($done > 0) {
            $this->info("Tim AI Marketing: {$done} langkah diproses.");
        }

        return self::SUCCESS;
    }
}
