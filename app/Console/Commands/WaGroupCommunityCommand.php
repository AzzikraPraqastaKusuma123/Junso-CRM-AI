<?php

namespace App\Console\Commands;

use App\Services\WaGroupCommunityService;
use App\Services\WaGroupFollowUpService;
use Illuminate\Console\Command;

/**
 * Tugas berkala bot grup WhatsApp:
 *   crm:wa-group-community announcements  kirim pengumuman yang sudah waktunya (tiap menit)
 *   crm:wa-group-community weekly         rangkuman 7 hari ke lonceng Owner dan Admin (Senin pagi)
 */
class WaGroupCommunityCommand extends Command
{
    protected $signature = 'crm:wa-group-community {task : announcements, followup, atau weekly}';

    protected $description = 'Kirim pengumuman terjadwal, tindak lanjut antrean dan Butuh Admin, serta rangkuman mingguan bot grup WhatsApp';

    public function handle(WaGroupCommunityService $community): int
    {
        return match ($this->argument('task')) {
            'announcements' => $this->announcements($community),
            'followup' => $this->followUp(),
            'weekly' => $this->weekly($community),
            default => $this->invalid(),
        };
    }

    private function announcements(WaGroupCommunityService $community): int
    {
        $count = $community->sendDueAnnouncements();
        $this->info("{$count} pengumuman diproses.");

        return self::SUCCESS;
    }

    private function followUp(): int
    {
        $r = app(WaGroupFollowUpService::class)->run();
        $this->info("Antrean dijawab {$r['answered']}, dioper ke Admin {$r['escalated']}, pengingat {$r['reminded']}, kembali ke mode bot {$r['returned']}.");

        return self::SUCCESS;
    }

    private function weekly(WaGroupCommunityService $community): int
    {
        $this->info($community->notifyWeeklySummary() ? 'Rangkuman mingguan dikirim.' : 'Grup sepi minggu ini, rangkuman tidak dikirim.');

        return self::SUCCESS;
    }

    private function invalid(): int
    {
        $this->error('Tugas tidak dikenal. Pakai: announcements, followup, atau weekly.');

        return self::INVALID;
    }
}
