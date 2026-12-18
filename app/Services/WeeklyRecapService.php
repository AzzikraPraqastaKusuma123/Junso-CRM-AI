<?php

namespace App\Services;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Models\WeeklyRecap;
use App\Services\Assistant\GeminiAssistant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Ringkasan mingguan NOT & chat: apa yang selesai, yang tertunda, keputusan
 * penting, dan kontribusi tiap orang. Dibuat tiap Senin untuk minggu lalu
 * (Senin–Minggu WIB) dan disimpan permanen. Angka selalu dari database;
 * Gemini hanya menulis narasinya. Tanpa nominal rupiah karena dibaca semua tim.
 */
class WeeklyRecapService
{
    public const TZ = 'Asia/Jakarta';

    private const LIST_LIMIT = 10;

    public function __construct(
        private readonly GeminiAssistant $ai,
        private readonly ActivityService $activity,
    ) {}

    /** Senin minggu lalu (WIB). */
    public function lastWeekStart(?Carbon $now = null): Carbon
    {
        return ($now ?? now())->copy()->timezone(self::TZ)->startOfWeek(Carbon::MONDAY)->subWeek()->startOfDay();
    }

    public function generate(?Carbon $weekStart = null, bool $force = false): WeeklyRecap
    {
        $start = ($weekStart ?? $this->lastWeekStart())->copy()->timezone(self::TZ)->startOfWeek(Carbon::MONDAY)->startOfDay();
        $end = $start->copy()->addDays(6)->endOfDay();

        $existing = WeeklyRecap::query()->whereDate('week_start', $start->toDateString())->first();
        if ($existing !== null && ! $force) {
            return $existing;
        }

        $facts = $this->facts($start, $end);
        $narrative = $this->ai->write($this->prompt($facts), 'weekly.recap');
        if ($narrative !== null) {
            // Ringkasan dibaca semua tim: jangan sampai ada nominal uang.
            $narrative = (string) preg_replace('/Rp\s?-?[\d.,]+(\s?(jt|juta|rb|ribu|miliar|m)\b)?/iu', '(disembunyikan)', $narrative);
        }

        $payload = [
            'week_end' => $end->toDateString(),
            'summary' => $narrative ?? $this->fallbackSummary($facts),
            'facts' => $facts,
            'engine' => $narrative !== null ? 'gemini' : 'rules',
        ];

        if ($existing !== null) {
            $existing->update($payload);

            return $existing->refresh();
        }

        $recap = WeeklyRecap::query()->create(['week_start' => $start->toDateString(), ...$payload]);

        foreach ([UserRole::Owner, UserRole::Karyawan] as $role) {
            $this->activity->record(
                actor: null,
                module: 'NOT',
                message: "Ringkasan mingguan {$recap->label()} sudah siap: {$facts['totals']['completed']} NOT selesai, {$facts['totals']['open']} masih berjalan, ".count($facts['decisions']).' keputusan penting.',
                link: "/tasks?recap={$recap->id}",
                targetRole: $role,
                action: 'weekly_recap.created',
            );
        }

        return $recap;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(WeeklyRecap $r): array
    {
        return [
            'id' => $r->id,
            'label' => $r->label(),
            'week_start' => $r->week_start->toDateString(),
            'week_end' => $r->week_end->toDateString(),
            'summary' => $r->summary,
            'facts' => $r->facts,
            'engine' => $r->engine,
            'created_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(Carbon $startWib, Carbon $endWib): array
    {
        $from = $startWib->copy()->utc();
        $to = $endWib->copy()->utc();
        // Judul NOT pribadi diganti tulisan umum karena ringkasan ini dibaca seluruh tim.
        $titleOf = fn (?DailyTask $t): string => $t?->is_private ? 'NOT pribadi' : Str::limit((string) $t?->title, 70);

        $completed = DailyTask::query()->regular()->with('assignee:id,name')
            ->where('status', TaskStatus::Completed->value)
            ->whereBetween('completed_at', [$from, $to])
            ->orderBy('completed_at')
            ->get();

        $created = DailyTask::query()->regular()->whereBetween('created_at', [$from, $to])->count();

        // NOT yang masih berjalan per akhir minggu (dijadwalkan s.d. minggu ini, belum selesai).
        $open = DailyTask::query()->regular()->with('assignee:id,name')
            ->where('status', '!=', TaskStatus::Completed->value)
            ->whereDate('task_date', '<=', $endWib->toDateString())
            ->orderBy('task_date')
            ->get();

        $messages = DailyTaskMessage::query()->whereBetween('created_at', [$from, $to]);
        $decisions = DailyTaskMessage::query()->with(['task:id,title', 'sender:id,name'])
            ->whereHas('task', fn ($q) => $q->where('is_private', false))
            ->where('is_decision', true)
            ->where(fn ($q) => $q->whereBetween('decision_marked_at', [$from, $to])->orWhereBetween('created_at', [$from, $to]))
            ->orderBy('created_at')
            ->limit(20)
            ->get();

        $people = User::query()
            ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn (User $u): array => [
                'name' => $u->name,
                'role' => $u->userRole()->label(),
                'completed' => $completed->where('assigned_to', $u->id)->count(),
                'open' => $open->where('assigned_to', $u->id)->count(),
                'messages' => (clone $messages)->where('user_id', $u->id)->count(),
                'proofs' => (clone $messages)->where('user_id', $u->id)->where('is_proof', true)->count(),
            ])
            ->filter(fn (array $p): bool => $p['completed'] + $p['open'] + $p['messages'] > 0)
            ->values()
            ->all();

        $orders = OmnichannelOrder::query()->whereBetween('ordered_at', [$from, $to]);

        return [
            'period' => ['start' => $startWib->toDateString(), 'end' => $endWib->toDateString()],
            'totals' => [
                'created' => $created,
                'completed' => $completed->count(),
                'open' => $open->count(),
                'overdue' => $open->filter(fn (DailyTask $t): bool => $t->task_date->toDateString() < $endWib->toDateString())->count(),
                'revision' => $open->where('status', TaskStatus::Revision)->count(),
                'messages' => (clone $messages)->count(),
                'proofs' => (clone $messages)->where('is_proof', true)->count(),
                'orders' => (clone $orders)->count(),
                'orders_shipped' => OmnichannelOrder::query()->whereBetween('shipped_at', [$from, $to])->count(),
            ],
            'completed' => $completed->take(self::LIST_LIMIT)->map(fn (DailyTask $t): array => [
                'id' => $t->id,
                'title' => $titleOf($t),
                'who' => $t->assignee?->name ?? 'Semua Karyawan',
            ])->values()->all(),
            'open' => $open->take(self::LIST_LIMIT)->map(fn (DailyTask $t): array => [
                'id' => $t->id,
                'title' => $titleOf($t),
                'who' => $t->assignee?->name ?? 'Semua Karyawan',
                'status' => $t->status->label(),
                'since' => $t->task_date->toDateString(),
            ])->values()->all(),
            'decisions' => $decisions->filter(fn (DailyTaskMessage $m): bool => $m->task !== null)->map(fn (DailyTaskMessage $m): array => [
                'task_id' => $m->daily_task_id,
                'task' => $titleOf($m->task),
                'text' => Str::limit((string) ($m->message ?: $m->attachment_name ?: 'Lampiran'), 160),
                'by' => $m->sender?->name ?? 'Pengguna',
            ])->values()->all(),
            'people' => $people,
        ];
    }

    /** @param  array<string, mixed>  $facts */
    private function prompt(array $facts): string
    {
        return 'Kamu adalah asisten internal brand skincare Junso. Tulis ringkasan mingguan tim (3–5 kalimat, bahasa Indonesia natural dan hangat) '
            .'dari data JSON NOT (catatan/tugas) dan chat minggu lalu berikut. Sebut apa yang selesai, apa yang masih tertunda/terlambat dan siapa yang perlu dibantu, '
            .'serta keputusan penting bila ada. Apresiasi yang berkontribusi dengan menyebut nama. Gunakan **tebal** untuk angka penting. '
            .'JANGAN menyebut rupiah atau angka keuangan. Jangan mengarang data. Jangan membuat daftar poin karena rincian sudah ditampilkan terpisah. '
            .'Akhiri dengan satu kalimat fokus minggu ini.'
            ."\n\n".json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /** @param  array<string, mixed>  $facts */
    private function fallbackSummary(array $facts): string
    {
        $t = $facts['totals'];
        if ($t['created'] + $t['completed'] + $t['open'] + $t['messages'] === 0) {
            return 'Minggu lalu belum ada aktivitas NOT maupun chat yang tercatat.';
        }

        $parts = ["Minggu lalu tim menyelesaikan **{$t['completed']} NOT** dari **{$t['created']}** NOT baru, dengan **{$t['messages']}** pesan dan **{$t['proofs']}** bukti kerja."];

        if ($t['open'] > 0) {
            $parts[] = "Masih ada **{$t['open']} NOT berjalan**".($t['overdue'] > 0 ? ", **{$t['overdue']}** di antaranya lewat jadwal" : '').($t['revision'] > 0 ? " dan **{$t['revision']}** perlu revisi" : '').'.';
        }

        if (($facts['decisions'] ?? []) !== []) {
            $parts[] = 'Tercatat **'.count($facts['decisions']).' keputusan penting** yang perlu diingat bersama.';
        }

        $top = collect($facts['people'])->sortByDesc('completed')->first();
        if ($top !== null && $top['completed'] > 0) {
            $parts[] = "Terima kasih **{$top['name']}** yang paling banyak menyelesaikan NOT ({$top['completed']}).";
        }

        $parts[] = $t['open'] > 0
            ? 'Fokus minggu ini: tuntaskan NOT yang masih berjalan lebih dulu.'
            : 'Fokus minggu ini: pertahankan ritme kerja yang rapi.';

        return implode(' ', $parts);
    }
}
