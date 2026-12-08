<?php

namespace App\Services\Assistant;

use App\Enums\TaskStatus;
use App\Enums\UnifiedOrderStatus;
use App\Enums\UserRole;
use App\Models\AssistantBriefing;
use App\Models\Channel;
use App\Models\DailyTask;
use App\Models\LoginAuditLog;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\CrmSettingsService;
use App\Services\ErpReportService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Update harian asisten: satu ringkasan per peran per hari.
 *
 * Dibuat oleh jadwal (crm:assistant-briefing) pada jam yang diatur
 * Administrator, dan juga dibuat otomatis saat pertama kali diminta bila
 * jadwal server belum berjalan. Angka selalu dari database; bila Gemini
 * aktif, kalimat pembukanya ditulis ulang oleh AI dari angka yang sama.
 */
class BriefingService
{
    private const TZ = 'Asia/Jakarta';

    public function __construct(
        private readonly CrmSettingsService $settings,
        private readonly GeminiAssistant $ai,
    ) {}

    public function briefingTime(): string
    {
        $t = (string) $this->settings->get('assistant_briefing_time');

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) ? $t : '07:00';
    }

    /** Tanggal update yang berlaku sekarang (sebelum jamnya: update kemarin). */
    public function currentDate(): Carbon
    {
        $now = now(self::TZ);
        [$h, $m] = array_map('intval', explode(':', $this->briefingTime()));
        $release = $now->copy()->setTime($h, $m);

        return ($now->lt($release) ? $now->copy()->subDay() : $now)->startOfDay();
    }

    public function forUser(User $user): ?AssistantBriefing
    {
        if (! Schema::hasTable('assistant_briefings')) {
            return null;
        }

        $role = $user->userRole();
        $date = $this->currentDate();

        return AssistantBriefing::query()
            ->where('role', $role->value)
            ->whereDate('briefing_date', $date->toDateString())
            ->first()
            ?? $this->generate($role, $date);
    }

    public function generate(UserRole $role, Carbon $date, bool $force = false): AssistantBriefing
    {
        $existing = AssistantBriefing::query()
            ->where('role', $role->value)
            ->whereDate('briefing_date', $date->toDateString())
            ->first();

        if ($existing !== null && ! $force) {
            return $existing;
        }

        $data = $role === UserRole::Administrator ? $this->adminBriefing($date) : $this->businessBriefing($date, $role === UserRole::Owner);

        $narrative = $this->ai->write($this->aiPrompt($role, $data['facts']), 'assistant.briefing');
        if ($narrative !== null && $role !== UserRole::Owner) {
            $narrative = (string) preg_replace('/Rp\s?-?[\d.,]+(\s?(jt|juta|rb|ribu|miliar|m)\b)?/iu', '(disembunyikan)', $narrative);
        }

        $payload = [
            'reply' => $narrative ?? $data['reply'],
            'blocks' => $data['blocks'],
            'suggestions' => $data['suggestions'],
            'engine' => $narrative !== null ? 'gemini' : 'rules',
        ];

        if ($existing !== null) {
            $existing->update($payload);

            return $existing;
        }

        return AssistantBriefing::query()->create([
            'role' => $role->value,
            'briefing_date' => $date->toDateString(),
            ...$payload,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(AssistantBriefing $b): array
    {
        return [
            'id' => $b->role.'-'.$b->briefing_date->toDateString().'-'.$b->updated_at?->timestamp,
            'date' => $b->briefing_date->toDateString(),
            'date_label' => $b->briefing_date->locale('id')->translatedFormat('l, j F Y'),
            'reply' => $b->reply,
            'blocks' => $b->blocks ?? [],
            'suggestions' => $b->suggestions ?? [],
            'engine' => $b->engine,
        ];
    }

    // ---------------------------------------------------------------------

    /**
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, facts: array<string, mixed>}
     */
    private function businessBriefing(Carbon $date, bool $owner): array
    {
        $yStart = $date->copy()->subDay();
        $yEnd = $date->copy();
        $y = $this->daySales($yStart, $yEnd);
        $prev = $this->daySales($yStart->copy()->subDay(), $yStart);

        // Tren 7 hari (pcs per hari, WIB).
        $points = [];
        for ($i = 7; $i >= 1; $i--) {
            $s = $date->copy()->subDays($i);
            $points[] = ['label' => $s->locale('id')->translatedFormat('j M'), 'value' => $this->daySales($s, $s->copy()->addDay())['units']];
        }

        $toShip = OmnichannelOrder::query()->whereIn('status_unified', [UnifiedOrderStatus::ReadyToShip->value, UnifiedOrderStatus::Processing->value])->count();
        $unpaid = OmnichannelOrder::query()->where('status_unified', UnifiedOrderStatus::Unpaid->value)->count();

        // Aturan sama dengan kartu "Stok minimum" di dashboard (InventoryService).
        $lowAll = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->get()
            ->filter(fn (MasterSku $sku): bool => $sku->isLowStock())
            ->sortBy(fn (MasterSku $sku): int => $sku->effectiveStock())
            ->values();
        $low = $lowAll->take(5)->map(fn (MasterSku $sku) => (object) [
            'name' => $sku->name,
            'product_name' => $sku->product_name,
            'stock_on_hand' => $sku->effectiveStock(),
        ]);

        $activeTasks = DailyTask::query()->whereIn('status', [TaskStatus::Pending->value, TaskStatus::InProgress->value, TaskStatus::Revision->value])->count();
        $toReview = DailyTask::query()->where('status', TaskStatus::Submitted->value)->count();

        $live = Schema::hasTable('live_sessions')
            ? DB::table('live_sessions')->where('started_at', '>=', $yStart->copy()->utc())->where('started_at', '<', $yEnd->copy()->utc())
                ->selectRaw('count(*) as n, coalesce(sum(units_sold),0) as units')->first()
            : null;
        $content = Schema::hasTable('content_posts')
            ? DB::table('content_posts')->where('posted_at', '>=', $yStart->copy()->utc())->where('posted_at', '<', $yEnd->copy()->utc())->count()
            : 0;

        $lastPaid = OmnichannelOrder::query()->whereIn('status_unified', ErpReportService::PAID_STATUSES)->max('ordered_at');
        $yLabel = $yStart->locale('id')->translatedFormat('l, j F');

        // Teks dasar (dipakai bila AI tidak aktif).
        $lines = [];
        if ($y['orders'] > 0) {
            $diff = $prev['units'] > 0 ? (int) round(($y['units'] - $prev['units']) / $prev['units'] * 100) : null;
            $lines[] = "Kemarin ({$yLabel}) terjual **{$y['units']} pcs** dari **{$y['orders']} pesanan**"
                .($owner ? ', omzet **'.$this->rp($y['gross']).'**' : '')
                .($diff !== null ? ' ('.($diff >= 0 ? 'naik' : 'turun').' '.abs($diff).'% dari hari sebelumnya).' : '.');
        } else {
            $lines[] = "Kemarin ({$yLabel}) belum ada pesanan lunas."
                .($lastPaid ? ' Pesanan lunas terakhir tanggal '.Carbon::parse($lastPaid)->timezone(self::TZ)->locale('id')->translatedFormat('j F Y').'.' : '');
        }

        $todo = [];
        if ($toShip > 0) {
            $todo[] = ['text' => "Kemas dan kirim {$toShip} pesanan yang menunggu.", 'tone' => 'warning'];
        }
        if ($unpaid > 0) {
            $todo[] = ['text' => "{$unpaid} pesanan belum dibayar, pantau atau ingatkan pembeli.", 'tone' => null];
        }
        foreach ($low as $sku) {
            $todo[] = ['text' => ($sku->product_name ?: $sku->name).": stok tinggal {$sku->stock_on_hand} pcs, perlu restok.", 'tone' => 'danger'];
        }
        if ($activeTasks > 0) {
            $todo[] = ['text' => "{$activeTasks} tugas NOT masih berjalan.", 'tone' => null];
        }
        if ($owner && $toReview > 0) {
            $todo[] = ['text' => "{$toReview} tugas menunggu Anda periksa.", 'tone' => 'warning'];
        }
        if (($live->n ?? 0) == 0 && $content === 0) {
            $todo[] = ['text' => 'Kemarin belum ada Live atau konten yang dicatat. Catat agar performanya bisa dianalisis.', 'tone' => null];
        }

        $lines[] = $todo === [] ? 'Tidak ada hal mendesak hari ini. Semua aman.' : 'Ini yang perlu diperhatikan hari ini:';

        $stats = [
            ['label' => 'Pcs terjual kemarin', 'value' => "{$y['units']} pcs"],
            ['label' => 'Pesanan lunas', 'value' => (string) $y['orders']],
            ['label' => 'Siap dikirim', 'value' => (string) $toShip, 'tone' => $toShip > 0 ? 'warning' : null],
            ['label' => 'Stok minimum', 'value' => $lowAll->count().' item', 'tone' => $lowAll->count() > 0 ? 'danger' : null],
        ];
        if ($owner) {
            array_splice($stats, 2, 0, [['label' => 'Omzet kemarin', 'value' => $this->rp($y['gross'])]]);
        }

        $blocks = [['type' => 'stats', 'items' => $stats]];
        if (array_sum(array_column($points, 'value')) > 0) {
            $blocks[] = ['type' => 'line', 'title' => 'Pcs terjual 7 hari terakhir', 'unit' => 'pcs', 'points' => $points];
        }
        if ($todo !== []) {
            $blocks[] = ['type' => 'list', 'title' => 'Fokus hari ini', 'items' => $todo];
        }

        return [
            'reply' => implode("\n\n", $lines),
            'blocks' => $blocks,
            'suggestions' => ['Ringkasan penjualan 7 hari', 'Stok yang hampir habis', 'Pesanan siap kirim', 'Produk terlaris bulan ini'],
            'facts' => [
                'tanggal_update' => $date->toDateString(),
                'kemarin' => ['tanggal' => $yStart->toDateString(), 'pesanan_lunas' => $y['orders'], 'pcs' => $y['units']] + ($owner ? ['omzet_rp' => $y['gross']] : []),
                'hari_sebelumnya' => ['pesanan_lunas' => $prev['orders'], 'pcs' => $prev['units']],
                'pcs_7_hari' => $points,
                'pesanan_siap_kirim' => $toShip,
                'pesanan_belum_bayar' => $unpaid,
                'stok_menipis' => $low->map(fn ($s) => ['produk' => $s->product_name ?: $s->name, 'stok' => $s->stock_on_hand])->all(),
                'tugas_aktif' => $activeTasks,
                'tugas_menunggu_dicek' => $owner ? $toReview : null,
                'live_kemarin' => ['sesi' => (int) ($live->n ?? 0), 'pcs' => (int) ($live->units ?? 0)],
                'konten_kemarin' => $content,
                'pesanan_lunas_terakhir' => $lastPaid ? Carbon::parse($lastPaid)->timezone(self::TZ)->toDateString() : null,
            ],
        ];
    }

    /**
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, facts: array<string, mixed>}
     */
    private function adminBriefing(Carbon $date): array
    {
        $since = $date->copy()->subDay()->utc();
        $until = $date->copy()->utc();

        $ok = SyncLog::query()->where('status', 'success')->whereBetween('created_at', [$since, $until])->count();
        $failed = SyncLog::query()->where('status', 'failed')->whereBetween('created_at', [$since, $until])->count();
        $badLogins = LoginAuditLog::query()->whereIn('event', ['captcha_failed', 'login_failed', 'locked_out'])->whereBetween('created_at', [$since, $until])->count();
        $channels = Channel::query()->get(['name', 'is_active', 'last_synced_at']);
        $inactiveUsers = User::query()->where('is_active', false)->count();

        $todo = [];
        if ($failed > 0) {
            $todo[] = ['text' => "{$failed} sinkronisasi gagal kemarin. Periksa Log Sinkron.", 'tone' => 'danger'];
        }
        if ($badLogins > 0) {
            $todo[] = ['text' => "{$badLogins} percobaan login gagal kemarin. Periksa Audit Login.", 'tone' => 'warning'];
        }
        foreach ($channels->where('is_active', false) as $c) {
            $todo[] = ['text' => "Toko {$c->name} belum aktif.", 'tone' => null];
        }

        return [
            'reply' => "Kemarin ada **{$ok} sinkronisasi berhasil** dan **{$failed} gagal**, serta **{$badLogins} login gagal**."
                ."\n\n".($todo === [] ? 'Sistem berjalan normal.' : 'Yang perlu dicek hari ini:'),
            'blocks' => array_values(array_filter([
                ['type' => 'stats', 'items' => [
                    ['label' => 'Sinkron berhasil', 'value' => (string) $ok],
                    ['label' => 'Sinkron gagal', 'value' => (string) $failed, 'tone' => $failed > 0 ? 'danger' : null],
                    ['label' => 'Login gagal', 'value' => (string) $badLogins, 'tone' => $badLogins > 0 ? 'warning' : null],
                    ['label' => 'Akun nonaktif', 'value' => (string) $inactiveUsers],
                ]],
                $todo !== [] ? ['type' => 'list', 'title' => 'Fokus hari ini', 'items' => $todo] : null,
            ])),
            'suggestions' => ['Status koneksi toko', 'Login gagal 24 jam', 'Jumlah akun tim'],
            'facts' => [
                'sinkron_berhasil' => $ok,
                'sinkron_gagal' => $failed,
                'login_gagal' => $badLogins,
                'toko' => $channels->map(fn ($c) => ['nama' => $c->name, 'aktif' => (bool) $c->is_active, 'sinkron_terakhir' => $c->last_synced_at?->toDateTimeString()])->all(),
            ],
        ];
    }

    /**
     * @return array{orders: int, units: int, gross: int}
     */
    private function daySales(Carbon $startWib, Carbon $endWib): array
    {
        $orders = OmnichannelOrder::query()
            ->whereIn('status_unified', ErpReportService::PAID_STATUSES)
            ->where('is_sample', false)
            ->where('ordered_at', '>=', $startWib->copy()->utc())
            ->where('ordered_at', '<', $endWib->copy()->utc());

        $ids = (clone $orders)->pluck('id');

        return [
            'orders' => $ids->count(),
            'units' => $ids->isEmpty() ? 0 : (int) DB::table('omnichannel_order_items')->whereIn('omnichannel_order_id', $ids)->sum('qty'),
            'gross' => (int) (clone $orders)->sum('gross_amount'),
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function aiPrompt(UserRole $role, array $facts): string
    {
        $name = (string) $this->settings->get('assistant_name') ?: 'Asisten Junso';
        $rule = match ($role) {
            UserRole::Owner => 'Pembaca adalah Owner; boleh menyebut rupiah.',
            UserRole::Karyawan => 'Pembaca adalah karyawan; JANGAN menyebut rupiah, omzet, laba, atau harga. Pakai pcs dan jumlah.',
            UserRole::Administrator => 'Pembaca adalah administrator sistem; bahas hanya koneksi, sinkronisasi, dan keamanan login.',
        };

        return "Kamu adalah {$name}, asisten internal brand skincare Junso. Tulis update pagi singkat (2–4 kalimat, bahasa Indonesia natural, ramah, tanpa salam pembuka panjang) dari data JSON berikut. {$rule} "
            .'Gunakan **tebal** untuk angka penting. Jangan mengarang angka di luar data. Bila penjualan kemarin kosong, katakan apa adanya. Akhiri dengan satu kalimat fokus hari ini. Jangan membuat daftar poin karena daftar sudah ditampilkan terpisah.'
            ."\n\n".json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    private function rp(int $v): string
    {
        return 'Rp '.number_format($v, 0, ',', '.');
    }
}
