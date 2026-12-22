<?php

namespace App\Console\Commands;

use App\Services\Agents\AiScheduleService;
use App\Services\Agents\LiveNoticeService;
use App\Services\Agents\PostingBellService;
use App\Services\Social\FirstCommentService;
use App\Services\Social\SocialPublishService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Tiap menit: lanjutkan draf video yang sedang ditonton Gemini, buat draf pengumuman LIVE,
 * kirim tahap "Sedang LIVE" begitu LIVE terdeteksi, samakan status Jadwal AI dengan mesin posting,
 * bunyikan lonceng untuk posting yang tayang atau gagal, dan kirim komentar pertama yang sudah disetujui.
 */
class JadwalAiSyncCommand extends Command
{
    protected $signature = 'crm:jadwal-ai-sync';

    protected $description = 'Lanjutkan draf Jadwal AI, pengumuman LIVE, status posting, dan lonceng posting';

    public function handle(AiScheduleService $schedule, LiveNoticeService $live, PostingBellService $bells, FirstCommentService $comments): int
    {
        $steps = [
            'draf video selesai' => fn (): int => $schedule->processPending(),
            'draf LIVE baru' => fn (): int => $live->autoDraft(),
            'pengumuman LIVE diproses' => fn (): int => $live->tick(),
            'rencana dicek' => fn (): int => $schedule->syncOpen(),
            'lonceng posting' => fn (): int => $bells->scan(),
        ];
        // Komentar pertama hanya dikirim dari server yang memang memposting, sama seperti mesin posting.
        if (SocialPublishService::enabledHere()) {
            $steps['komentar pertama'] = fn (): int => $comments->run();
        }

        foreach ($steps as $label => $step) {
            try {
                $this->info("{$label}: ".$step());
            } catch (Throwable $e) {
                report($e);
                $this->error("{$label}: gagal, ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
