<?php

namespace App\Console\Commands;

use App\Models\ContentLinkAnalysis;
use App\Services\AiMarketing\ContentLinkAnalyzer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Melanjutkan Analisis Link yang halamannya sudah ditutup.
 * Analisis yang baru disentuh halaman dilewati supaya tidak berebut.
 */
class AnalyzeContentLinksCommand extends Command
{
    protected $signature = 'crm:content-link-analyze {--limit=3 : Jumlah analisis sekali jalan}';

    protected $description = 'Menjalankan Analisis Link konten video yang masih antre.';

    public function handle(ContentLinkAnalyzer $analyzer): int
    {
        // Sebelum migrasi 000091 dijalankan, jadwal tiap menit tidak boleh error.
        if (! Schema::hasTable('content_link_analyses')) {
            return self::SUCCESS;
        }

        // Analisis yang macet lebih dari 6 jam dihentikan supaya tidak berputar terus.
        ContentLinkAnalysis::query()
            ->whereIn('status', [ContentLinkAnalysis::QUEUED, ContentLinkAnalysis::PROCESSING])
            ->where('created_at', '<=', now()->subHours(6))
            ->update([
                'status' => ContentLinkAnalysis::FAILED,
                'error' => 'Analisis terlalu lama tertunda. Tekan Coba lagi.',
                'finished_at' => now(),
            ]);

        $rows = ContentLinkAnalysis::query()
            ->whereIn('status', [ContentLinkAnalysis::QUEUED, ContentLinkAnalysis::PROCESSING])
            ->where('updated_at', '<=', now()->subSeconds(30))
            ->orderBy('updated_at')
            ->limit(max(1, min(10, (int) $this->option('limit'))))
            ->get();

        foreach ($rows as $row) {
            $analyzer->process($row);
        }

        $this->info('[analisis-link] '.$rows->count());

        return self::SUCCESS;
    }
}
