<?php

namespace App\Services;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\LiveCrew;
use App\Models\LiveCrewShift;
use App\Models\LiveHostSlot;
use App\Models\LiveScheduleLog;
use App\Models\User;
use App\Models\UserPermission;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Jadwal Host Live di NOT: shift bulanan per crew dan blok live per jam.
 *
 * Aturan pemeriksaan:
 * - Bentrok: satu orang di dua blok yang jamnya bertumpuk. Ditolak saat input.
 * - Hari tidak masuk: blok live di hari LIBUR, CUTI, SAKIT, atau IZIN. Diberi tanda.
 * - Di luar jam shift: blok di luar jam shift A, B, atau C hari itu. Dihitung sebagai jam lembur.
 */
class HostLiveScheduleService
{
    public const TZ = 'Asia/Jakarta';

    public const LANES = [
        'tiktok' => 'TikTok FEVES',
        'shopee' => 'Shopee FEVES',
        'external' => 'Live luar',
        'content' => 'Konten',
        'break' => 'Istirahat',
        'operator' => 'Operator',
    ];

    /** Blok yang dihitung sebagai jam live. */
    public const LIVE_LANES = ['tiktok', 'shopee', 'external'];

    public const SHIFT_CODES = [
        'A' => ['label' => 'Shift A', 'work' => true],
        'B' => ['label' => 'Shift B', 'work' => true],
        'C' => ['label' => 'Shift C', 'work' => true],
        'FULL' => ['label' => 'Full day', 'work' => true],
        'HALF' => ['label' => 'Setengah hari', 'work' => true],
        'LIBUR' => ['label' => 'Libur', 'work' => false],
        'CUTI' => ['label' => 'Cuti', 'work' => false],
        'SICK' => ['label' => 'Sakit', 'work' => false],
        'UNPAID' => ['label' => 'Izin tanpa gaji', 'work' => false],
    ];

    /** Jam shift yang berlaku sejak Agustus 2026. */
    public const DEFAULT_TIMES = [
        'A' => ['07:00', '16:00'],
        'B' => ['10:00', '19:00'],
        'C' => ['13:00', '22:00'],
    ];

    public function pageData(string $date, bool $canEdit): array
    {
        $day = $this->parseDate($date);
        $monthStart = $day->startOfMonth();
        $monthEnd = $day->endOfMonth();
        $now = CarbonImmutable::now(self::TZ);

        $crews = LiveCrew::query()->orderByRaw("case when role = 'host' then 0 else 1 end")
            ->orderBy('is_freelance')->orderBy('sort_order')->orderBy('name')->get();

        $shifts = LiveCrewShift::query()->with('updater:id,name')
            ->whereBetween('shift_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->get();
        $shiftMap = [];
        foreach ($shifts as $s) {
            $shiftMap[$s->live_crew_id][$s->shift_date->toDateString()] = $s;
        }

        $monthSlots = LiveHostSlot::query()->with(['crew:id,name,role,is_freelance', 'creator:id,name', 'updater:id,name'])
            ->whereBetween('slot_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->orderBy('slot_date')->orderBy('start_hour')->get();
        $slotsByDate = $monthSlots->groupBy(fn (LiveHostSlot $s): string => $s->slot_date->toDateString());

        $flags = [];
        $dayInfo = [];
        foreach ($slotsByDate as $d => $list) {
            $flags[$d] = $this->flagsFor($list, $shiftMap);
            $dayInfo[$d] = [
                'slots' => $list->count(),
                'live_hours' => $list->whereIn('lane', self::LIVE_LANES)
                    ->sum(fn (LiveHostSlot $s): int => $s->end_hour - $s->start_hour),
                'conflicts' => collect($flags[$d])->filter(fn (array $f): bool => $f['conflict'] !== null)->count(),
                'off_day' => collect($flags[$d])->filter(fn (array $f): bool => $f['off_day'] !== null)->count(),
                'empty_host' => $list->whereNull('live_crew_id')->count(),
            ];
        }

        $daySlots = ($slotsByDate[$day->toDateString()] ?? collect())
            ->map(fn (LiveHostSlot $s): array => $this->presentSlot($s, $flags[$day->toDateString()][$s->id] ?? null))
            ->values()->all();

        $updated = LiveHostSlot::query()->with('updater:id,name')->latest('updated_at')->first();

        return [
            'date' => $day->toDateString(),
            'month' => $monthStart->format('Y-m'),
            'today' => $now->toDateString(),
            'now_hour' => (int) $now->format('G'),
            'can_edit' => $canEdit,
            'lanes' => collect(self::LANES)->map(fn (string $l, string $v): array => ['value' => $v, 'label' => $l])->values()->all(),
            'shift_codes' => collect(self::SHIFT_CODES)->map(fn (array $c, string $code): array => [
                'code' => $code, 'label' => $c['label'], 'work' => $c['work'],
            ])->values()->all(),
            'shift_times' => $this->monthTimes($shifts),
            'crews' => $crews->map(fn (LiveCrew $c): array => [
                'id' => $c->id,
                'name' => $c->name,
                'role' => $c->role,
                'is_freelance' => $c->is_freelance,
                'is_active' => $c->is_active,
            ])->all(),
            'shifts' => collect($shiftMap)->map(fn (array $days): array => collect($days)->map(fn (LiveCrewShift $s): array => [
                'code' => $s->code,
                'note' => $s->note,
                'time' => $s->starts_at ? $s->starts_at.'-'.$s->ends_at : null,
                'by' => $s->updater?->name,
            ])->all())->all(),
            'days' => $dayInfo,
            'day_slots' => $daySlots,
            'summary' => $this->summary($crews, $monthSlots, $shiftMap, $flags),
            'editors' => $this->editors(),
            'logs' => LiveScheduleLog::query()->with('user:id,name')->latest('id')->limit(40)->get()
                ->map(fn (LiveScheduleLog $l): array => [
                    'id' => $l->id,
                    'by' => $l->user?->name ?? 'Sistem',
                    'action' => $l->action,
                    'summary' => $l->summary,
                    'date' => $l->affected_date?->toDateString(),
                    'at' => $l->created_at?->timezone(self::TZ)->format('d/m/Y H.i'),
                ])->all(),
            'last_update' => $updated ? [
                'by' => $updated->updater?->name,
                'at' => $updated->updated_at?->timezone(self::TZ)->format('d/m H.i'),
            ] : null,
        ];
    }

    /**
     * Simpan blok baru, bisa diulang ke beberapa tanggal sekaligus.
     *
     * @return array{created: int, skipped: list<string>, warnings: list<string>}
     */
    public function createSlots(array $data, User $user): array
    {
        $dates = $this->repeatDates($data['slot_date'], $data['repeat_until'] ?? null, $data['weekdays'] ?? null);
        $created = 0;
        $skipped = [];
        $warnings = [];

        $madeDates = [];
        DB::transaction(function () use ($dates, $data, $user, &$created, &$skipped, &$warnings, &$madeDates): void {
            foreach ($dates as $date) {
                $attrs = [...$this->slotAttributes($data), 'slot_date' => $date];
                $clash = $this->clash($attrs, null);
                if ($clash !== null) {
                    if (count($dates) === 1) {
                        throw ValidationException::withMessages(['live_crew_id' => $clash]);
                    }
                    $skipped[] = $this->shortDate($date);

                    continue;
                }
                LiveHostSlot::query()->create([...$attrs, 'created_by' => $user->id, 'updated_by' => $user->id]);
                $created++;
                $madeDates[] = $date;
                if (($w = $this->offDayWarning($attrs)) !== null) {
                    $warnings[] = $w;
                }
            }
        });

        if ($madeDates !== []) {
            $where = count($madeDates) === 1
                ? $this->shortDate($madeDates[0])
                : count($madeDates).' tanggal, '.$this->shortDate($madeDates[0]).' sampai '.$this->shortDate(end($madeDates));
            $this->log($user, 'tambah', 'Menambah '.$this->describe($this->slotAttributes($data)).', '.$where, $madeDates[0]);
        }

        return ['created' => $created, 'skipped' => $skipped, 'warnings' => array_values(array_unique($warnings))];
    }

    public function updateSlot(LiveHostSlot $slot, array $data, User $user): ?string
    {
        $attrs = [...$this->slotAttributes($data), 'slot_date' => $slot->slot_date->toDateString()];
        if (($clash = $this->clash($attrs, $slot->id)) !== null) {
            throw ValidationException::withMessages(['live_crew_id' => $clash]);
        }
        $before = $this->describe($slot->only(['lane', 'start_hour', 'end_hour', 'live_crew_id', 'location']));
        $slot->update([...$attrs, 'updated_by' => $user->id]);
        $after = $this->describe($attrs);
        $this->log($user, 'ubah', $before === $after
            ? 'Mengubah catatan '.$after.', '.$this->shortDate($attrs['slot_date'])
            : 'Mengubah '.$before.' menjadi '.$after.', '.$this->shortDate($attrs['slot_date']), $attrs['slot_date']);

        return $this->offDayWarning($attrs);
    }

    /**
     * Salin semua blok satu hari ke rentang tanggal lain.
     *
     * @return array{days: int, slots: int, skipped: int}
     */
    public function copyDay(string $from, string $start, string $end, ?array $weekdays, bool $replace, User $user): array
    {
        $source = LiveHostSlot::query()->whereDate('slot_date', $from)->get();
        if ($source->isEmpty()) {
            throw ValidationException::withMessages(['from' => 'Tanggal sumber belum punya jadwal untuk disalin.']);
        }
        $dates = array_values(array_filter(
            $this->repeatDates($start, $end, $weekdays),
            fn (string $d): bool => $d !== $from,
        ));
        if ($dates === []) {
            throw ValidationException::withMessages(['to_start' => 'Pilih tanggal tujuan selain tanggal sumber.']);
        }

        $days = 0;
        $slots = 0;
        $skipped = 0;
        DB::transaction(function () use ($source, $dates, $replace, $user, &$days, &$slots, &$skipped): void {
            foreach ($dates as $date) {
                $existing = LiveHostSlot::query()->whereDate('slot_date', $date);
                if ($existing->exists()) {
                    if (! $replace) {
                        $skipped++;

                        continue;
                    }
                    $existing->delete();
                }
                foreach ($source as $s) {
                    LiveHostSlot::query()->create([
                        'slot_date' => $date,
                        'start_hour' => $s->start_hour,
                        'end_hour' => $s->end_hour,
                        'lane' => $s->lane,
                        'live_crew_id' => $s->live_crew_id,
                        'location' => $s->location,
                        'note' => $s->note,
                        'created_by' => $user->id,
                        'updated_by' => $user->id,
                    ]);
                    $slots++;
                }
                $days++;
            }
        });

        if ($days > 0) {
            $this->log($user, 'salin', sprintf('Menyalin jadwal %s ke %d hari, %s sampai %s%s', $this->shortDate($from), $days, $this->shortDate($dates[0]), $this->shortDate(end($dates)), $replace ? ', jadwal lama diganti' : ''), $dates[0]);
        }

        return ['days' => $days, 'slots' => $slots, 'skipped' => $skipped];
    }

    /** Isi atau hapus shift satu crew untuk satu tanggal atau rentang tanggal. */
    public function setShifts(LiveCrew $crew, string $from, ?string $to, ?string $code, ?string $note, ?array $weekdays, User $user): int
    {
        $dates = $this->repeatDates($from, $to, $weekdays);
        $count = 0;
        DB::transaction(function () use ($crew, $dates, $code, $note, $user, &$count): void {
            foreach ($dates as $date) {
                if ($code === null) {
                    $count += LiveCrewShift::query()->where('live_crew_id', $crew->id)->whereDate('shift_date', $date)->delete();

                    continue;
                }
                $times = $this->timesFor($code, $date);
                LiveCrewShift::query()->updateOrCreate(
                    ['live_crew_id' => $crew->id, 'shift_date' => $date],
                    ['code' => $code, 'starts_at' => $times[0] ?? null, 'ends_at' => $times[1] ?? null, 'note' => $note, 'updated_by' => $user->id],
                );
                $count++;
            }
        });

        if ($count > 0) {
            $span = count($dates) === 1 ? $this->shortDate($dates[0]) : $this->shortDate($dates[0]).' sampai '.$this->shortDate(end($dates));
            $this->log($user, 'shift', $code === null
                ? "Mengosongkan shift {$crew->name}, {$span}"
                : "Mengisi shift {$crew->name} ".self::SHIFT_CODES[$code]['label'].", {$count} hari, {$span}", $dates[0]);
        }

        return $count;
    }

    public function deleteSlot(LiveHostSlot $slot, User $user): void
    {
        $date = $slot->slot_date->toDateString();
        $text = $this->describe($slot->only(['lane', 'start_hour', 'end_hour', 'live_crew_id', 'location']));
        $slot->delete();
        $this->log($user, 'hapus', 'Menghapus '.$text.', '.$this->shortDate($date), $date);
    }

    public function log(User $user, string $action, string $summary, ?string $date = null): void
    {
        LiveScheduleLog::query()->create([
            'user_id' => $user->id,
            'action' => $action,
            'summary' => mb_substr($summary, 0, 255),
            'affected_date' => $date,
        ]);
    }

    /** Nama Owner dan karyawan yang ditunjuk membuat jadwal. */
    public function editors(): array
    {
        $granted = UserPermission::query()->where('permission', Permission::LiveScheduleManage->value)->pluck('user_id');

        return User::query()->where('is_active', true)
            ->where(fn ($q) => $q->where('role', UserRole::Owner->value)
                ->orWhere(fn ($k) => $k->where('role', UserRole::Karyawan->value)->whereIn('id', $granted)))
            ->orderByRaw("case when role = 'owner' then 0 else 1 end")->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'is_owner' => $u->userRole() === UserRole::Owner])
            ->all();
    }

    /** Ringkas satu blok untuk riwayat, contoh: TikTok FEVES 19 sampai 22 Tasya. */
    private function describe(array $a): string
    {
        $name = ! empty($a['live_crew_id']) ? LiveCrew::query()->whereKey($a['live_crew_id'])->value('name') : null;

        return trim(sprintf('%s %s %s%s',
            self::LANES[$a['lane']] ?? $a['lane'],
            $this->hourRange((int) $a['start_hour'], (int) $a['end_hour']),
            $name ?? 'host belum diisi',
            ! empty($a['location']) ? ' di '.$a['location'] : '',
        ));
    }

    // ------------------------------------------------------------------
    // Pembantu
    // ------------------------------------------------------------------

    public function parseDate(?string $date): CarbonImmutable
    {
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
            try {
                return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TZ);
            } catch (\Throwable) {
                // Jatuh ke hari ini.
            }
        }

        return CarbonImmutable::now(self::TZ)->startOfDay();
    }

    /** @return list<string> */
    private function repeatDates(string $from, ?string $until, ?array $weekdays): array
    {
        $start = $this->parseDate($from);
        $end = $until ? $this->parseDate($until) : $start;
        if ($end->lt($start)) {
            throw ValidationException::withMessages(['repeat_until' => 'Tanggal akhir harus sama atau sesudah tanggal mulai.']);
        }
        if ($start->diffInDays($end) > 62) {
            throw ValidationException::withMessages(['repeat_until' => 'Paling banyak 62 hari sekali isi.']);
        }
        $days = $weekdays ? array_map('intval', $weekdays) : null;
        $out = [];
        for ($d = $start; $d->lte($end); $d = $d->addDay()) {
            if ($days === null || in_array($d->dayOfWeek, $days, true)) {
                $out[] = $d->toDateString();
            }
        }

        return $out;
    }

    private function slotAttributes(array $data): array
    {
        return [
            'start_hour' => (int) $data['start_hour'],
            'end_hour' => (int) $data['end_hour'],
            'lane' => $data['lane'],
            'live_crew_id' => $data['live_crew_id'] ?? null,
            'location' => filled($data['location'] ?? null) ? trim($data['location']) : null,
            'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
        ];
    }

    /** Pesan bila orang yang sama sudah punya blok di jam yang bertumpuk. */
    private function clash(array $attrs, ?int $ignoreId): ?string
    {
        if (empty($attrs['live_crew_id'])) {
            return null;
        }
        $other = LiveHostSlot::query()->with('crew:id,name')
            ->whereDate('slot_date', $attrs['slot_date'])
            ->where('live_crew_id', $attrs['live_crew_id'])
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->where('start_hour', '<', $attrs['end_hour'])
            ->where('end_hour', '>', $attrs['start_hour'])
            ->first();

        return $other === null ? null : sprintf(
            '%s sudah dijadwalkan di %s jam %s pada %s. Pilih orang atau jam lain.',
            $other->crew?->name ?? 'Orang ini',
            self::LANES[$other->lane] ?? $other->lane,
            $this->hourRange($other->start_hour, $other->end_hour),
            $this->shortDate($attrs['slot_date']),
        );
    }

    private function offDayWarning(array $attrs): ?string
    {
        if (empty($attrs['live_crew_id']) || $attrs['lane'] === 'break') {
            return null;
        }
        $shift = LiveCrewShift::query()->with('crew:id,name')->where('live_crew_id', $attrs['live_crew_id'])
            ->whereDate('shift_date', $attrs['slot_date'])->first();
        if ($shift === null || (self::SHIFT_CODES[$shift->code]['work'] ?? true)) {
            return null;
        }

        return sprintf('%s tercatat %s pada %s.', $shift->crew?->name, strtolower(self::SHIFT_CODES[$shift->code]['label']), $this->shortDate($attrs['slot_date']));
    }

    /**
     * Tanda per blok: bentrok, hari tidak masuk, dan jam di luar shift.
     *
     * @param  Collection<int, LiveHostSlot>  $slots
     * @return array<int, array{conflict: ?string, off_day: ?string, outside_hours: int}>
     */
    private function flagsFor(Collection $slots, array $shiftMap): array
    {
        $flags = [];
        foreach ($slots as $s) {
            $flags[$s->id] = ['conflict' => null, 'off_day' => null, 'outside_hours' => 0];
            if ($s->live_crew_id === null) {
                continue;
            }
            foreach ($slots as $o) {
                if ($o->id !== $s->id && $o->live_crew_id === $s->live_crew_id
                    && $o->start_hour < $s->end_hour && $o->end_hour > $s->start_hour) {
                    $flags[$s->id]['conflict'] = sprintf('Bentrok dengan %s jam %s', self::LANES[$o->lane] ?? $o->lane, $this->hourRange($o->start_hour, $o->end_hour));
                    break;
                }
            }
            if ($s->lane === 'break') {
                continue;
            }
            $shift = $shiftMap[$s->live_crew_id][$s->slot_date->toDateString()] ?? null;
            if ($shift === null) {
                continue;
            }
            if (! (self::SHIFT_CODES[$shift->code]['work'] ?? true)) {
                $flags[$s->id]['off_day'] = 'Tercatat '.strtolower(self::SHIFT_CODES[$shift->code]['label']).' di jadwal shift';

                continue;
            }
            if ($shift->starts_at && $shift->ends_at) {
                $from = (int) substr($shift->starts_at, 0, 2);
                $to = (int) substr($shift->ends_at, 0, 2);
                $flags[$s->id]['outside_hours'] = max(0, $from - $s->start_hour) + max(0, $s->end_hour - $to);
            }
        }

        return $flags;
    }

    private function presentSlot(LiveHostSlot $s, ?array $flag): array
    {
        return [
            'id' => $s->id,
            'start_hour' => $s->start_hour,
            'end_hour' => $s->end_hour,
            'lane' => $s->lane,
            'crew_id' => $s->live_crew_id,
            'crew_name' => $s->crew?->name,
            'is_freelance' => (bool) $s->crew?->is_freelance,
            'location' => $s->location,
            'note' => $s->note,
            'created_by_name' => $s->creator?->name,
            'created_at_label' => $s->created_by !== null ? $s->created_at?->timezone(self::TZ)->format('d/m/Y H.i') : null,
            'updated_by_name' => $s->updater?->name,
            'updated_at_label' => $s->updated_by !== null ? $s->updated_at?->timezone(self::TZ)->format('d/m/Y H.i') : null,
            'input_by' => $s->updater?->name ?? $s->creator?->name,
            'input_at' => ($s->updated_by ?? $s->created_by) !== null ? $s->updated_at?->timezone(self::TZ)->format('d/m/Y H.i') : null,
            'conflict' => $flag['conflict'] ?? null,
            'off_day' => $flag['off_day'] ?? null,
            'outside_hours' => $flag['outside_hours'] ?? 0,
        ];
    }

    /** @param  Collection<int, LiveCrew>  $crews */
    private function summary(Collection $crews, Collection $slots, array $shiftMap, array $flags): array
    {
        $rows = [];
        foreach ($crews as $c) {
            $mine = $slots->where('live_crew_id', $c->id);
            $hours = fn (string $lane): int => $mine->where('lane', $lane)->sum(fn (LiveHostSlot $s): int => $s->end_hour - $s->start_hour);
            $codes = collect($shiftMap[$c->id] ?? [])->countBy(fn (LiveCrewShift $s): string => $s->code);
            $outside = $mine->sum(fn (LiveHostSlot $s): int => $flags[$s->slot_date->toDateString()][$s->id]['outside_hours'] ?? 0);
            $row = [
                'crew_id' => $c->id,
                'name' => $c->name,
                'role' => $c->role,
                'is_freelance' => $c->is_freelance,
                'tiktok' => $hours('tiktok'),
                'shopee' => $hours('shopee'),
                'external' => $hours('external'),
                'content' => $hours('content'),
                'operator' => $hours('operator'),
                'live_days' => $mine->whereIn('lane', [...self::LIVE_LANES, 'operator'])
                    ->map(fn (LiveHostSlot $s): string => $s->slot_date->toDateString())->unique()->count(),
                'outside_hours' => $outside,
                'work_days' => $codes->only(['A', 'B', 'C', 'FULL', 'HALF'])->sum(),
                'libur' => $codes->get('LIBUR', 0),
                'cuti' => $codes->get('CUTI', 0),
                'sick' => $codes->get('SICK', 0),
                'unpaid' => $codes->get('UNPAID', 0),
            ];
            $row['live_total'] = $row['tiktok'] + $row['shopee'] + $row['external'];
            if ($row['live_total'] + $row['content'] + $row['operator'] + $codes->sum() > 0 || ($c->is_active && ! $c->is_freelance)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** Jam shift A, B, C yang tercatat bulan ini, atau jam baku bila belum ada. */
    private function monthTimes(Collection $shifts): array
    {
        $out = [];
        foreach (self::DEFAULT_TIMES as $code => [$a, $b]) {
            $found = $shifts->first(fn (LiveCrewShift $s): bool => $s->code === $code && $s->starts_at !== null);
            $out[$code] = $found ? $found->starts_at.'-'.$found->ends_at : $a.'-'.$b;
        }

        return $out;
    }

    /** Jam shift untuk kode tertentu: ikuti jam yang sudah dipakai di bulan itu. */
    private function timesFor(string $code, string $date): ?array
    {
        if (! isset(self::DEFAULT_TIMES[$code])) {
            return null;
        }
        $day = $this->parseDate($date);
        $used = LiveCrewShift::query()->where('code', $code)->whereNotNull('starts_at')
            ->whereBetween('shift_date', [$day->startOfMonth()->toDateString(), $day->endOfMonth()->toDateString()])->first();

        return $used ? [$used->starts_at, $used->ends_at] : self::DEFAULT_TIMES[$code];
    }

    public function hourRange(int $start, int $end): string
    {
        return sprintf('%02d sampai %02d', $start, $end);
    }

    private function shortDate(string $date): string
    {
        return CarbonImmutable::parse($date)->locale('id')->translatedFormat('j M');
    }
}
