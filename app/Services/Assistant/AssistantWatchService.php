<?php

namespace App\Services\Assistant;

use App\Enums\UserRole;
use App\Models\OmnichannelOrder;
use App\Models\WaGroupSession;
use App\Services\ActivityService;
use App\Services\ErpReportService;
use App\Services\JunsoWebAdminService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Peringatan proaktif AI asisten. Dijalankan berkala dan hanya membunyikan
 * lonceng bila ada yang perlu ditindak. Tiap peringatan punya jeda sendiri
 * supaya lonceng tidak berulang.
 */
class AssistantWatchService
{
    /** Transfer menunggu verifikasi lebih dari ini dianggap perlu dicek. */
    public const TRANSFER_WAIT_HOURS = 2;

    public const SKIN_CLUB_WAIT_HOURS = 24;

    public const WA_UNREAD_MINUTES = 30;

    /** Penjualan hari ini di bawah persentase ini dari rata-rata dianggap turun. */
    public const SALES_DROP_PERCENT = 60;

    public function __construct(
        private readonly JunsoWebAdminService $web,
        private readonly ActivityService $activity,
    ) {}

    /** @return list<string> kunci peringatan yang dibunyikan */
    public function run(): array
    {
        return array_values(array_filter([
            ...$this->websiteChecks(),
            $this->waGroupCheck(),
            $this->salesCheck(),
        ]));
    }

    /** @return list<string|null> */
    private function websiteChecks(): array
    {
        try {
            $summary = $this->web->get('/summary');
        } catch (RuntimeException) {
            return [];
        }

        return [
            $this->agedCounter(
                key: 'transfer',
                count: (int) ($summary['awaiting_verification'] ?? 0),
                hours: self::TRANSFER_WAIT_HOURS,
                message: fn (int $n): string => "{$n} bukti transfer website menunggu verifikasi lebih dari ".self::TRANSFER_WAIT_HOURS.' jam. Cek di Admin Website agar pesanan segera diproses.',
                link: '/website-admin?tab=pesanan&status=menunggu_verifikasi',
                action: 'assistant.watch.transfer',
            ),
            $this->agedCounter(
                key: 'skin-club',
                count: (int) ($summary['memberships_pending'] ?? 0),
                hours: self::SKIN_CLUB_WAIT_HOURS,
                message: fn (int $n): string => "{$n} pendaftaran Skin Club menunggu lebih dari ".self::SKIN_CLUB_WAIT_HOURS.' jam.',
                link: '/website-admin?tab=skin-club',
                action: 'assistant.watch.skin-club',
            ),
        ];
    }

    /**
     * Antrean yang belum kosong sejak lama. Waktu pertama terlihat disimpan di
     * cache dan dihapus saat antrean kosong lagi.
     */
    private function agedCounter(string $key, int $count, int $hours, \Closure $message, string $link, string $action): ?string
    {
        $seenKey = "assistant-watch:{$key}:since";
        if ($count === 0) {
            Cache::forget($seenKey);

            return null;
        }

        $since = Carbon::parse(Cache::rememberForever($seenKey, fn (): string => now()->toIso8601String()));
        if ($since->gt(now()->subHours($hours))) {
            return null;
        }

        // Paling sering sekali tiap 3 jam per jenis peringatan.
        if (! Cache::add("assistant-watch:{$key}:sent", 1, now()->addHours(3))) {
            return null;
        }

        $this->notify($message($count), $link, $action, [UserRole::Owner, UserRole::Administrator]);

        return $key;
    }

    private function waGroupCheck(): ?string
    {
        $stale = WaGroupSession::query()
            ->where('mode', WaGroupSession::MODE_ADMIN)
            ->where('unread_for_admin', '>', 0)
            ->where('last_message_at', '<=', now()->subMinutes(self::WA_UNREAD_MINUTES))
            ->get();

        if ($stale->isEmpty() || ! Cache::add('assistant-watch:wa-unread:sent', 1, now()->addHours(2))) {
            return null;
        }

        $names = $stale->take(3)->map(fn (WaGroupSession $s): string => $s->displayGroupName())->implode(', ');
        $this->notify(
            'Grup WA dalam mode admin belum dibalas lebih dari '.self::WA_UNREAD_MINUTES." menit: {$names}.",
            '/admin/wa-groups?session='.$stale->first()->id,
            'assistant.watch.wa-unread',
            [UserRole::Owner, UserRole::Administrator],
        );

        return 'wa-unread';
    }

    /**
     * Penjualan hari ini dibanding rata-rata hari yang sama 4 minggu terakhir
     * sampai jam yang sama. Dicek setelah jam 15.00 WIB, sekali sehari, khusus Owner.
     */
    private function salesCheck(): ?string
    {
        $nowWib = now()->setTimezone('Asia/Jakarta');
        if ($nowWib->hour < 15) {
            return null;
        }

        $sum = function (Carbon $dayStartWib) use ($nowWib): float {
            $from = $dayStartWib->copy()->utc();
            $to = $dayStartWib->copy()->setTime($nowWib->hour, $nowWib->minute)->utc();

            return (float) OmnichannelOrder::query()
                ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
                ->where('is_sample', false)
                ->whereBetween('ordered_at', [$from, $to])
                ->sum('gross_amount');
        };

        $today = $sum($nowWib->copy()->startOfDay());
        $past = array_map(fn (int $w): float => $sum($nowWib->copy()->startOfDay()->subWeeks($w)), [1, 2, 3, 4]);
        $baseline = array_sum($past) / 4;

        if ($baseline <= 0 || $today >= $baseline * self::SALES_DROP_PERCENT / 100) {
            return null;
        }
        if (! Cache::add('assistant-watch:sales:'.$nowWib->toDateString(), 1, now()->addDay())) {
            return null;
        }

        $percent = (int) round($today / $baseline * 100);
        $this->notify(
            "Penjualan hari ini sampai jam {$nowWib->format('H:i')} WIB baru {$percent}% dari rata-rata hari {$nowWib->locale('id')->translatedFormat('l')} 4 minggu terakhir. Tanya AI asisten untuk melihat kanal mana yang turun.",
            '/sales-analytics',
            'assistant.watch.sales-drop',
            [UserRole::Owner],
        );

        return 'sales';
    }

    /** @param  list<UserRole>  $roles */
    private function notify(string $message, string $link, string $action, array $roles): void
    {
        foreach ($roles as $role) {
            $this->activity->record(null, 'AI Asisten', $message, null, $link, null, $role, $action);
        }
    }
}
