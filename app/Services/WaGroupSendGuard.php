<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\CrmSetting;
use App\Models\WaGroupMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Anti blokir nomor bot: batas pesan keluar per hari dan peringatan saat mendekati batas.
 * Yang dihitung adalah pesan bot dan pesan Admin atau pengumuman ke grup sejak pukul 00.00 WIB.
 * Balasan manual Admin tetap boleh terkirim walau batas tercapai; yang ditahan hanya kiriman otomatis.
 */
class WaGroupSendGuard
{
    public const SETTING = 'wa_group_daily_limit';

    public const DEFAULT_LIMIT = 300;

    public const MIN_LIMIT = 20;

    public const MAX_LIMIT = 2000;

    /** Persen batas yang memicu peringatan dini. */
    public const WARN_PERCENT = 80;

    public function __construct(
        private readonly ActivityService $activity,
    ) {}

    public static function dailyLimit(): int
    {
        $raw = CrmSetting::get(self::SETTING);
        $value = is_numeric($raw) ? (int) $raw : self::DEFAULT_LIMIT;

        return max(self::MIN_LIMIT, min(self::MAX_LIMIT, $value));
    }

    public function sentToday(): int
    {
        $start = Carbon::now('Asia/Jakarta')->startOfDay()->utc();

        return WaGroupMessage::query()
            ->whereIn('sender_type', [WaGroupMessage::SENDER_BOT, WaGroupMessage::SENDER_ADMIN])
            ->where('created_at', '>=', $start)
            ->count();
    }

    /** Kiriman otomatis masih boleh hari ini? */
    public function canAutoSend(): bool
    {
        return $this->sentToday() < self::dailyLimit();
    }

    /** Panggil setelah pesan keluar dicatat: beri peringatan sekali per hari saat mendekati atau mencapai batas. */
    public function afterSend(): void
    {
        $limit = self::dailyLimit();
        $sent = $this->sentToday();
        $day = Carbon::now('Asia/Jakarta')->toDateString();

        if ($sent >= $limit) {
            if (Cache::add("wa-group:limit-hit:{$day}", 1, now()->addDay())) {
                $this->warn("Batas kirim harian bot grup WA tercapai: {$sent} dari {$limit} pesan. Bot berhenti membalas otomatis sampai besok pukul 00.00 WIB. Balasan manual Admin tetap bisa dikirim.", 'wa-group.limit-hit');
            }

            return;
        }

        if ($sent * 100 >= $limit * self::WARN_PERCENT && Cache::add("wa-group:limit-warn:{$day}", 1, now()->addDay())) {
            $this->warn("Bot grup WA sudah mengirim {$sent} dari batas {$limit} pesan hari ini. Kurangi pengumuman agar nomor bot aman dari blokir.", 'wa-group.limit-warn');
        }
    }

    private function warn(string $message, string $action): void
    {
        foreach ([UserRole::Owner, UserRole::Administrator] as $role) {
            $this->activity->record(null, 'Grup WA', $message, null, '/admin/wa-groups', null, $role, $action);
        }
    }
}
