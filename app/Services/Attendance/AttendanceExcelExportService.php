<?php

namespace App\Services\Attendance;

use App\Models\AttendanceLocation;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * Pembuat file Excel (.xlsx) absensi 3 sheet yang mengikuti format payroll perusahaan
 * ("absensi 26 NOV sd 25 DES"):
 *   1. ABSEN        — Rekap Denda Keterlambatan (kiri) + Ringkasan per Karyawan + Rekap Izin/Tidak Masuk/Sakit (kanan)
 *   2. REKAP ABSEN  — Rincian denda dikelompokkan per karyawan dengan subtotal oranye (#FF6600) & grand total
 *   3. MASTER DATA  — Log kronologis C/In & C/Out per karyawan dengan penanda oranye nama & kuning TELAT
 *
 * Murni PHP + ZipArchive (tanpa library tambahan), ringan, dan seluruh subtotal memakai rumus Excel asli (=SUM).
 */
class AttendanceExcelExportService
{
    private const MONTHS_ID = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
        7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];

    private const S_DEFAULT = 0;

    private const S_TITLE = 1;

    private const S_SUBTITLE = 2;

    private const S_BOLD = 3;

    private const S_TH = 4;

    private const S_TH_LEFT = 5;

    private const S_CELL = 6;

    private const S_CELL_CENTER = 7;

    private const S_CELL_NUM = 8;

    private const S_TOTAL_LABEL = 9;

    private const S_TOTAL_NUM = 10;

    private const S_ORANGE_NUM = 11;

    private const S_ORANGE_HEADER = 12;

    private const S_YELLOW_CELL = 13;

    private const S_YELLOW_CENTER = 14;

    private const S_ROSE_CELL = 15;

    private const S_PLAIN_NUM = 16;

    private const S_PLAIN_BOLD_NUM = 17;

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceSettings $settings,
    ) {}

    /**
     * Hitung rentang tanggal cut-off dari parameter bulan (YYYY-MM) atau tanggal eksplisit.
     * Contoh bawaan: bulan 2026-12 dengan cut-off 26 s/d 25 menghasilkan 2026-11-26 s/d 2026-12-25.
     *
     * @return array{from: Carbon, to: Carbon, label: string, slug: string}
     */
    public function resolvePeriod(Carbon $month, ?string $fromStr = null, ?string $toStr = null, string $mode = 'cutoff'): array
    {
        if (
            is_string($fromStr) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromStr) === 1
            && is_string($toStr) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toStr) === 1
        ) {
            $from = Carbon::createFromFormat('Y-m-d', $fromStr, AttendanceService::TZ)->startOfDay();
            $to = Carbon::createFromFormat('Y-m-d', $toStr, AttendanceService::TZ)->startOfDay();
            if ($to->lt($from)) {
                [$from, $to] = [$to, $from];
            }
            if ($from->diffInDays($to) > 366) {
                $to = $from->copy()->addDays(366);
            }
        } elseif ($mode === 'month') {
            $from = $month->copy()->startOfMonth()->startOfDay();
            $to = $month->copy()->endOfMonth()->startOfDay();
        } else {
            $all = $this->settings->all();
            $startDay = (int) ($all['excel_cutoff_start_day'] ?? 26);
            $endDay = (int) ($all['excel_cutoff_end_day'] ?? 25);

            if ($startDay > $endDay) {
                $prev = $month->copy()->subMonthNoOverflow();
                $from = $prev->copy()->day(min($startDay, $prev->daysInMonth))->startOfDay();
                $to = $month->copy()->day(min($endDay, $month->daysInMonth))->startOfDay();
            } else {
                $from = $month->copy()->day(min($startDay, $month->daysInMonth))->startOfDay();
                $to = $month->copy()->day(min($endDay, $month->daysInMonth))->startOfDay();
            }
        }

        $fromMon = self::MONTHS_ID[(int) $from->format('n')];
        $toMon = self::MONTHS_ID[(int) $to->format('n')];
        $label = sprintf(
            '%d %s %s s/d %d %s %s',
            (int) $from->format('j'),
            $fromMon,
            $from->format('Y'),
            (int) $to->format('j'),
            $toMon,
            $to->format('Y'),
        );
        $slug = sprintf(
            '%02d-%s-sd-%02d-%s-%s',
            (int) $from->format('j'),
            strtoupper($fromMon),
            (int) $to->format('j'),
            strtoupper($toMon),
            $to->format('Y'),
        );

        return ['from' => $from, 'to' => $to, 'label' => $label, 'slug' => $slug];
    }

    /**
     * Buat file Excel (.xlsx) dan kembalikan sebagai respons unduhan.
     *
     * @param  list<User>  $users
     */
    public function download(array $users, Carbon $from, Carbon $to, ?User $singleUser = null): BinaryFileResponse
    {
        $target = tempnam(sys_get_temp_dir(), 'attxlsx');
        if ($target === false) {
            throw new RuntimeException('Tidak bisa menyiapkan file Excel absensi.');
        }

        $this->save($target, $users, $from, $to);

        $fromMon = strtoupper(self::MONTHS_ID[(int) $from->format('n')]);
        $toMon = strtoupper(self::MONTHS_ID[(int) $to->format('n')]);
        $periodPart = sprintf(
            '%02d-%s-sd-%02d-%s-%s',
            (int) $from->format('j'),
            $fromMon,
            (int) $to->format('j'),
            $toMon,
            $to->format('Y'),
        );
        $who = $singleUser !== null ? '-'.Str::slug($singleUser->name ?: 'karyawan') : '';
        $filename = 'absensi'.$who.'-'.$periodPart.'.xlsx';

        return response()
            ->download($target, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'X-Content-Type-Options' => 'nosniff',
            ])
            ->deleteFileAfterSend();
    }

    /**
     * Tulis file .xlsx langsung ke path tujuan (dipakai oleh download() dan pengujian otomatis).
     *
     * @param  list<User>  $users
     */
    public function save(string $target, array $users, Carbon $from, Carbon $to): void
    {
        $dataset = $this->collectDataset($users, $from, $to);

        $sheet1Xml = $this->buildAbsenSheet($dataset);
        $sheet2Xml = $this->buildRekapSheet($dataset);
        $sheet3Xml = $this->buildMasterDataSheet($dataset);

        $zip = new ZipArchive;
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Tidak bisa membuat arsip file Excel.');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<bookViews><workbookView activeTab="0"/></bookViews>'
            .'<sheets>'
            .'<sheet name="ABSEN" sheetId="1" r:id="rId1"/>'
            .'<sheet name="REKAP ABSEN" sheetId="2" r:id="rId2"/>'
            .'<sheet name="MASTER DATA" sheetId="3" r:id="rId3"/>'
            .'</sheets>'
            .'<calcPr calcId="191029" fullCalcOnLoad="1"/>'
            .'</workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/>'
            .'<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/styles.xml', $this->buildStylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1Xml);
        $zip->addFromString('xl/worksheets/sheet2.xml', $sheet2Xml);
        $zip->addFromString('xl/worksheets/sheet3.xml', $sheet3Xml);
        $zip->close();
    }

    // ------------------------------------------------------------------ pengumpulan data

    /**
     * @param  list<User>  $users
     * @return array<string, mixed>
     */
    private function collectDataset(array $users, Carbon $from, Carbon $to): array
    {
        $userIds = array_map(fn (User $u): int => (int) $u->id, $users);
        $usersById = collect($users)->keyBy('id');

        $records = $userIds === []
            ? collect()
            : AttendanceRecord::query()
                ->with(['user:id,name', 'location:id,name'])
                ->whereIn('user_id', $userIds)
                ->whereDate('attendance_date', '>=', $from->toDateString())
                ->whereDate('attendance_date', '<=', $to->toDateString())
                ->orderBy('attendance_date')
                ->orderBy('user_id')
                ->get();

        $approvedRequests = $userIds === []
            ? collect()
            : AttendanceRequest::query()
                ->whereIn('user_id', $userIds)
                ->where('status', 'approved')
                ->whereIn('type', ['sick', 'excused', 'leave'])
                ->whereDate('start_date', '<=', $to->toDateString())
                ->whereDate('end_date', '>=', $from->toDateString())
                ->orderBy('start_date')
                ->get();

        $fineRows = [];
        $leaveRows = [];
        $leaveSeen = [];

        foreach ($records as $record) {
            /** @var User|null $u */
            $u = $record->user ?? $usersById->get($record->user_id);
            $upperName = mb_strtoupper(trim((string) ($u?->name ?? 'KARYAWAN')));
            $date = $record->attendance_date->copy()->setTimezone(AttendanceService::TZ);
            $dateUs = $date->format('m/d/Y');
            $dateKey = $date->toDateString();
            $fines = $this->settings->finesFor((int) $record->user_id);

            if ($record->status === AttendanceRecord::LATE && (int) $record->late_minutes > 0) {
                $hours = max(1, (int) ceil(((int) $record->late_minutes) / 60));
                $amount = $hours * $fines['late_per_hour'];
                $fineRows[] = [
                    'user_id' => (int) $record->user_id,
                    'date_sort' => $dateKey,
                    'date_us' => $dateUs,
                    'name' => $upperName,
                    'duration' => '-'.$hours.' jam',
                    'fine' => $amount,
                ];
            } elseif ($record->status === AttendanceRecord::ABSENT) {
                $fineRows[] = [
                    'user_id' => (int) $record->user_id,
                    'date_sort' => $dateKey,
                    'date_us' => $dateUs,
                    'name' => $upperName,
                    'duration' => 'TIDAK ABSEN',
                    'fine' => $fines['absent_per_day'],
                ];
                $leaveSeen[$record->user_id.'|'.$dateKey] = true;
                $leaveRows[] = [
                    'date_sort' => $dateKey,
                    'date_us' => $dateUs,
                    'name' => $upperName,
                    'sakit' => '',
                    'izin_alpha' => 'Izin/Alpha',
                    'note' => trim((string) ($record->note ?? '')),
                ];
            } elseif (in_array($record->status, [AttendanceRecord::SICK, AttendanceRecord::EXCUSED, AttendanceRecord::LEAVE], true)) {
                $leaveSeen[$record->user_id.'|'.$dateKey] = true;
                $leaveRows[] = [
                    'date_sort' => $dateKey,
                    'date_us' => $dateUs,
                    'name' => $upperName,
                    'sakit' => $record->status === AttendanceRecord::SICK ? 'Sakit' : '',
                    'izin_alpha' => $record->status === AttendanceRecord::LEAVE
                        ? 'Cuti'
                        : ($record->status === AttendanceRecord::EXCUSED ? 'Izin' : ''),
                    'note' => trim((string) ($record->note ?? '')),
                ];
            }
        }

        // Tambahkan pengajuan sakit/izin/cuti yang sudah disetujui bila belum ada baris catatan hariannya.
        foreach ($approvedRequests as $req) {
            /** @var User|null $u */
            $u = $usersById->get($req->user_id);
            if ($u === null) {
                continue;
            }
            $upperName = mb_strtoupper(trim((string) $u->name));
            $reqStart = Carbon::createFromFormat('Y-m-d', $req->start_date->toDateString(), AttendanceService::TZ)->startOfDay();
            $reqEnd = Carbon::createFromFormat('Y-m-d', $req->end_date->toDateString(), AttendanceService::TZ)->startOfDay();
            $cursor = $reqStart->copy()->max($from);
            $end = $reqEnd->copy()->min($to);
            for ($d = $cursor->copy(); $d->lte($end); $d->addDay()) {
                if (! $this->attendance->isWorkday($d)) {
                    continue;
                }
                $dateKey = $d->toDateString();
                $seenKey = $req->user_id.'|'.$dateKey;
                if (isset($leaveSeen[$seenKey])) {
                    continue;
                }
                $leaveSeen[$seenKey] = true;
                $leaveRows[] = [
                    'date_sort' => $dateKey,
                    'date_us' => $d->format('m/d/Y'),
                    'name' => $upperName,
                    'sakit' => $req->type === 'sick' ? 'Sakit' : '',
                    'izin_alpha' => $req->type === 'leave' ? 'Cuti' : ($req->type === 'excused' ? 'Izin' : ''),
                    'note' => trim((string) ($req->reason ?? '')),
                ];
            }
        }

        usort($fineRows, fn (array $a, array $b): int => [$a['date_sort'], $a['name']] <=> [$b['date_sort'], $b['name']]);
        usort($leaveRows, fn (array $a, array $b): int => [$a['date_sort'], $a['name']] <=> [$b['date_sort'], $b['name']]);

        // Kelompokkan denda per karyawan berdasarkan user_id (bukan nama teks) agar nama kembar tidak tergabung.
        $nameCounts = collect($users)->countBy(fn (User $u): string => mb_strtoupper(trim((string) $u->name)));
        $finesByPerson = [];
        foreach ($fineRows as $idx => $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            $displayName = ((int) ($nameCounts[$row['name']] ?? 0) > 1 && $uid > 0)
                ? $row['name'].' (#'.$uid.')'
                : $row['name'];
            $fineRows[$idx]['name'] = $displayName;
            $key = $uid > 0 ? 'u'.$uid : $displayName;
            if (! isset($finesByPerson[$key])) {
                $finesByPerson[$key] = ['name' => $displayName, 'rows' => [], 'total' => 0];
            }
            $finesByPerson[$key]['rows'][] = $fineRows[$idx];
            $finesByPerson[$key]['total'] += (int) $row['fine'];
        }

        // Data log mentah C/In & C/Out per karyawan untuk Sheet MASTER DATA.
        $recordsByUser = $records->groupBy('user_id');
        $masterPeople = [];
        foreach ($users as $user) {
            $userRecs = $recordsByUser->get($user->id, collect());
            $entries = [];
            $cinCount = 0;
            $coutCount = 0;

            foreach ($userRecs as $r) {
                $dateStr = $r->attendance_date->format('d/m/Y');
                // Absen yang ditolak Owner (status ABSENT) harus dicatat TIDAK ABSEN, bukan Tepat waktu.
                if ($r->status === AttendanceRecord::ABSENT || $r->review_status === 'rejected') {
                    $entries[] = [
                        'datetime' => $r->check_in_at !== null
                            ? $r->check_in_at->copy()->setTimezone(AttendanceService::TZ)->format('d/m/Y H:i:s')
                            : $dateStr,
                        'kind' => '-',
                        'status' => 'TIDAK ABSEN',
                        'note' => trim((string) ($r->review_note ?: ($r->note ?: 'Absen ditolak / Alpha'))),
                        'tone' => 'red',
                    ];

                    continue;
                }
                if ($r->check_in_at !== null) {
                    $cinCount++;
                    $isLate = $r->status === AttendanceRecord::LATE && (int) $r->late_minutes > 0;
                    $inTime = $r->check_in_at->copy()->setTimezone(AttendanceService::TZ)->format('d/m/Y H:i:s');
                    $note = $isLate
                        ? 'Telat '.(int) $r->late_minutes.' menit (-'.max(1, (int) ceil(((int) $r->late_minutes) / 60)).' jam)'
                        : ($r->mode === 'field' ? 'Dinas Luar' : ($r->mode === 'wfh' ? 'WFH' : 'Tepat waktu'));
                    $entries[] = [
                        'datetime' => $inTime,
                        'kind' => 'C/In',
                        'status' => $isLate ? 'TELAT' : 'TIDAK',
                        'note' => $note,
                        'tone' => $isLate ? 'yellow' : 'normal',
                    ];
                }
                if ($r->check_out_at !== null) {
                    $coutCount++;
                    $outTime = $r->check_out_at->copy()->setTimezone(AttendanceService::TZ)->format('d/m/Y H:i:s');
                    $workNote = $r->work_minutes !== null
                        ? sprintf('%d jam %d menit', intdiv((int) $r->work_minutes, 60), ((int) $r->work_minutes) % 60)
                        : '';
                    $entries[] = [
                        'datetime' => $outTime,
                        'kind' => 'C/Out',
                        'status' => 'TIDAK',
                        'note' => $workNote,
                        'tone' => 'normal',
                    ];
                }
                if ($r->check_in_at === null && $r->check_out_at === null) {
                    $label = match ($r->status) {
                        AttendanceRecord::ABSENT => 'TIDAK ABSEN',
                        AttendanceRecord::SICK => 'SAKIT',
                        AttendanceRecord::EXCUSED => 'IZIN',
                        AttendanceRecord::LEAVE => 'CUTI',
                        default => strtoupper((string) $r->status),
                    };
                    $entries[] = [
                        'datetime' => $dateStr,
                        'kind' => '-',
                        'status' => $label,
                        'note' => trim((string) ($r->note ?? '')),
                        'tone' => $r->status === AttendanceRecord::ABSENT ? 'rose' : 'normal',
                    ];
                }
            }

            $masterPeople[] = [
                'id' => (int) $user->id,
                'name' => mb_strtoupper(trim((string) $user->name)),
                'entries' => $entries,
                'cin' => $cinCount,
                'cout' => $coutCount,
            ];
        }

        $company = AttendanceLocation::query()->where('is_active', true)->orderBy('id')->value('name') ?: 'JUNSO';
        $fromMon = self::MONTHS_ID[(int) $from->format('n')];
        $toMon = self::MONTHS_ID[(int) $to->format('n')];
        $periodLabel = sprintf(
            '%d %s %s s/d %d %s %s',
            (int) $from->format('j'),
            $fromMon,
            $from->format('Y'),
            (int) $to->format('j'),
            $toMon,
            $to->format('Y'),
        );

        return [
            'company' => (string) $company,
            'from' => $from,
            'to' => $to,
            'period_label' => $periodLabel,
            'period_iso' => $from->toDateString().' -- '.$to->toDateString(),
            'fine_rows' => $fineRows,
            'leave_rows' => $leaveRows,
            'fines_by_person' => array_values($finesByPerson),
            'master_people' => $masterPeople,
            'generated_at' => $this->attendance->now()->format('d/m/Y'),
        ];
    }

    // ------------------------------------------------------------------ Sheet 1: ABSEN

    /** @param  array<string, mixed>  $d */
    private function buildAbsenSheet(array $d): string
    {
        $grid = [];
        $set = function (int $r, int $c, string|int $val, int $style, ?string $formula = null) use (&$grid): void {
            $grid[$r][$c] = ['v' => $val, 's' => $style, 'f' => $formula];
        };

        // Judul sisi kiri (Rekap Denda) & sisi kanan (Rekap Izin/Tidak Masuk/Sakit)
        $set(1, 0, 'Rekap Denda Keterlambatan Karyawan', self::S_TITLE);
        $set(1, 6, 'Rekap Izin/Tidak Masuk/Sakit Karyawan', self::S_TITLE);
        $set(2, 0, $d['period_label'], self::S_SUBTITLE);
        $set(2, 6, $d['period_label'], self::S_SUBTITLE);

        // Header tabel baris 3
        foreach (['No', 'Tanggal', 'Nama Karyawan', 'Waktu Keterlambatan', 'Denda'] as $i => $h) {
            $set(3, $i, $h, self::S_TH);
        }
        foreach (['No', 'Tanggal', 'Nama Karyawan', 'Sakit', 'Izin/Alpha', 'Keterangan'] as $i => $h) {
            $set(3, 6 + $i, $h, self::S_TH);
        }

        // Baris data Rekap Denda (kolom A..E)
        $fineRows = $d['fine_rows'];
        $r = 4;
        $totalFine = 0;
        if ($fineRows === []) {
            $set($r, 0, '-', self::S_CELL_CENTER);
            $set($r, 1, '-', self::S_CELL_CENTER);
            $set($r, 2, 'Tidak ada keterlambatan atau tidak absen', self::S_CELL);
            $set($r, 3, '-', self::S_CELL_CENTER);
            $set($r, 4, 0, self::S_CELL_NUM);
            $lastFineRow = $r;
            $r++;
        } else {
            foreach ($fineRows as $idx => $row) {
                $set($r, 0, $idx + 1, self::S_CELL_CENTER);
                $set($r, 1, $row['date_us'], self::S_CELL_CENTER);
                $set($r, 2, $row['name'], self::S_CELL);
                $set($r, 3, $row['duration'], self::S_CELL_CENTER);
                $set($r, 4, (int) $row['fine'], self::S_CELL_NUM);
                $totalFine += (int) $row['fine'];
                $r++;
            }
            $lastFineRow = $r - 1;
        }

        // Baris TOTAL tabel denda dengan rumus =SUM(E4:E{last})
        $set($r, 0, 'TOTAL', self::S_TOTAL_LABEL);
        $set($r, 1, '', self::S_TOTAL_LABEL);
        $set($r, 2, '', self::S_TOTAL_LABEL);
        $set($r, 3, '', self::S_TOTAL_LABEL);
        $set($r, 4, $totalFine, self::S_TOTAL_NUM, 'SUM(E4:E'.$lastFineRow.')');

        // Ringkasan Denda per Karyawan di bawah tabel (Kolom B & C, persis file contoh!)
        $summaryStart = $r + 3;
        $sr = $summaryStart;
        $finesByPerson = $d['fines_by_person'];
        if ($finesByPerson !== []) {
            foreach ($finesByPerson as $person) {
                $set($sr, 1, $person['name'], self::S_DEFAULT);
                $set($sr, 2, (int) $person['total'], self::S_PLAIN_NUM, 'SUMIF($C$4:$C$'.$lastFineRow.',B'.$sr.',$E$4:$E$'.$lastFineRow.')');
                $sr++;
            }
            $set($sr, 1, 'TOTAL', self::S_BOLD);
            $set($sr, 2, $totalFine, self::S_PLAIN_BOLD_NUM, 'SUM(C'.$summaryStart.':C'.($sr - 1).')');
        }

        // Baris data Rekap Izin/Tidak Masuk/Sakit (kolom G..L)
        $leaveRows = $d['leave_rows'];
        $lr = 4;
        if ($leaveRows === []) {
            $set($lr, 6, '-', self::S_CELL_CENTER);
            $set($lr, 7, '-', self::S_CELL_CENTER);
            $set($lr, 8, 'Tidak ada izin, sakit, atau alpha', self::S_CELL);
            $set($lr, 9, '', self::S_CELL_CENTER);
            $set($lr, 10, '', self::S_CELL_CENTER);
            $set($lr, 11, '', self::S_CELL);
        } else {
            foreach ($leaveRows as $idx => $row) {
                $set($lr, 6, $idx + 1, self::S_CELL_CENTER);
                $set($lr, 7, $row['date_us'], self::S_CELL_CENTER);
                $set($lr, 8, $row['name'], self::S_CELL);
                $set($lr, 9, $row['sakit'], self::S_CELL_CENTER);
                $set($lr, 10, $row['izin_alpha'], self::S_CELL_CENTER);
                $set($lr, 11, $row['note'], self::S_CELL);
                $lr++;
            }
        }

        $maxNameLen = 18;
        foreach ($d['master_people'] as $p) {
            $maxNameLen = max($maxNameLen, mb_strlen((string) $p['name']));
        }
        $nameColW = max(24, min(34, $maxNameLen + 4));

        $widths = [
            0 => 7, 1 => $nameColW, 2 => $nameColW, 3 => 22, 4 => 15,
            5 => 4,
            6 => 7, 7 => 14, 8 => $nameColW, 9 => 12, 10 => 14, 11 => 30,
        ];

        return $this->renderWorksheet($grid, $widths, freezeRow: 3);
    }

    // ------------------------------------------------------------------ Sheet 2: REKAP ABSEN

    /** @param  array<string, mixed>  $d */
    private function buildRekapSheet(array $d): string
    {
        $grid = [];
        $set = function (int $r, int $c, string|int $val, int $style, ?string $formula = null) use (&$grid): void {
            $grid[$r][$c] = ['v' => $val, 's' => $style, 'f' => $formula];
        };

        $set(2, 1, 'REKAP DENDA ABSENSI PER KARYAWAN', self::S_TITLE);
        $set(3, 1, $d['period_label'], self::S_SUBTITLE);

        // Header persis baris 5 kolom B..E: TANGGAL | JAM | DENDA | NAMA
        foreach (['TANGGAL', 'JAM', 'DENDA', 'NAMA'] as $i => $h) {
            $set(5, 1 + $i, $h, self::S_TH);
        }

        $r = 6;
        $subtotalRefs = [];
        $grandTotal = 0;
        $finesByPerson = $d['fines_by_person'];

        if ($finesByPerson === []) {
            $set($r, 1, '-', self::S_CELL_CENTER);
            $set($r, 2, 'Tidak ada keterlambatan atau alpha', self::S_CELL);
            $set($r, 3, 0, self::S_CELL_NUM);
            $set($r, 4, '-', self::S_CELL);
        } else {
            foreach ($finesByPerson as $person) {
                $startRow = $r;
                foreach ($person['rows'] as $row) {
                    $set($r, 1, $row['date_us'], self::S_CELL_CENTER);
                    $set($r, 2, $row['duration'], self::S_CELL_CENTER);
                    $set($r, 3, (int) $row['fine'], self::S_CELL_NUM);
                    $set($r, 4, $row['name'], self::S_CELL);
                    $r++;
                }
                $endRow = $r - 1;
                // Baris subtotal oranye (#FF6600) dengan rumus =SUM(D{start}:D{end})
                $set($r, 3, (int) $person['total'], self::S_ORANGE_NUM, 'SUM(D'.$startRow.':D'.$endRow.')');
                $subtotalRefs[] = 'D'.$r;
                $grandTotal += (int) $person['total'];
                $r += 2; // 1 baris kosong antar karyawan persis file contoh
            }

            // Grand Total di bawah seluruh subtotal
            $r++;
            $set($r, 2, 'TOTAL', self::S_BOLD);
            $set($r, 3, $grandTotal, self::S_PLAIN_BOLD_NUM, 'SUM('.implode(',', $subtotalRefs).')');
        }

        $maxNameLen = 18;
        foreach ($d['master_people'] as $p) {
            $maxNameLen = max($maxNameLen, mb_strlen((string) $p['name']));
        }
        $widths = [0 => 4, 1 => 15, 2 => 22, 3 => 15, 4 => max(26, min(34, $maxNameLen + 4))];

        return $this->renderWorksheet($grid, $widths, freezeRow: 5);
    }

    // ------------------------------------------------------------------ Sheet 3: MASTER DATA

    /** @param  array<string, mixed>  $d */
    private function buildMasterDataSheet(array $d): string
    {
        $grid = [];
        $set = function (int $r, int $c, string|int $val, int $style, ?string $formula = null) use (&$grid): void {
            $grid[$r][$c] = ['v' => $val, 's' => $style, 'f' => $formula];
        };

        $set(1, 0, 'Attendance Records (Master Data)', self::S_TITLE);
        $set(1, 3, '('.$d['company'].')', self::S_BOLD);
        $set(2, 0, 'Periode: '.$d['period_label'], self::S_SUBTITLE);
        $set(2, 3, $d['period_iso'], self::S_SUBTITLE);

        $r = 4;
        foreach ($d['master_people'] as $person) {
            $set($r, 0, 'Department: '.$d['company'], self::S_BOLD);
            $r++;

            // Banner nama karyawan berlatar oranye (#FF6600)
            $label = $person['name'].' ('.$person['id'].')';
            $set($r, 0, $label, self::S_ORANGE_HEADER);
            $set($r, 1, '', self::S_ORANGE_HEADER);
            $set($r, 2, '', self::S_ORANGE_HEADER);
            $set($r, 3, '', self::S_ORANGE_HEADER);
            $r++;

            foreach (['Tanggal dan Jam', 'Jenis', 'Status', 'Keterangan'] as $i => $h) {
                $set($r, $i, $h, self::S_TH_LEFT);
            }
            $r++;

            if ($person['entries'] === []) {
                $set($r, 0, 'Belum ada catatan absensi pada periode ini', self::S_CELL);
                $set($r, 1, '-', self::S_CELL_CENTER);
                $set($r, 2, '-', self::S_CELL_CENTER);
                $set($r, 3, '', self::S_CELL);
                $r++;
            } else {
                foreach ($person['entries'] as $entry) {
                    $cellStyle = match ($entry['tone']) {
                        'yellow' => self::S_YELLOW_CELL,
                        'rose' => self::S_ROSE_CELL,
                        default => self::S_CELL,
                    };
                    $centerStyle = match ($entry['tone']) {
                        'yellow' => self::S_YELLOW_CENTER,
                        'rose' => self::S_ROSE_CELL,
                        default => self::S_CELL_CENTER,
                    };
                    $set($r, 0, $entry['datetime'], $cellStyle);
                    $set($r, 1, $entry['kind'], $centerStyle);
                    $set($r, 2, $entry['status'], $centerStyle);
                    $set($r, 3, $entry['note'], $cellStyle);
                    $r++;
                }
            }

            $set($r, 0, 'C/In:', self::S_BOLD);
            $set($r, 1, (int) $person['cin'], self::S_PLAIN_BOLD_NUM);
            $r++;
            $set($r, 0, 'C/Out:', self::S_BOLD);
            $set($r, 1, (int) $person['cout'], self::S_PLAIN_BOLD_NUM);
            $r += 2;
        }

        $set($r, 0, 'Dicetak:', self::S_SUBTITLE);
        $set($r, 1, 'JUNSO CRM', self::S_SUBTITLE);
        $set($r, 3, $d['generated_at'], self::S_SUBTITLE);

        $widths = [0 => 26, 1 => 12, 2 => 16, 3 => 34];

        return $this->renderWorksheet($grid, $widths, freezeRow: 0);
    }

    // ------------------------------------------------------------------ OOXML serializer

    /**
     * @param  array<int, array<int, array{v: string|int, s: int, f: ?string}>>  $grid
     * @param  array<int, int>  $widths
     */
    private function renderWorksheet(array $grid, array $widths, int $freezeRow): string
    {
        ksort($grid);

        $colsXml = '';
        ksort($widths);
        foreach ($widths as $c => $w) {
            $colsXml .= '<col min="'.($c + 1).'" max="'.($c + 1).'" width="'.$w.'" customWidth="1"/>';
        }

        $viewsXml = $freezeRow > 0
            ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="'.$freezeRow.'" topLeftCell="A'.($freezeRow + 1).'" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            : '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';

        $rowsXml = '';
        foreach ($grid as $r => $cols) {
            ksort($cols);
            $cellsXml = '';
            foreach ($cols as $c => $cell) {
                $ref = $this->col($c).$r;
                $style = (int) $cell['s'];
                $formula = $cell['f'];
                $val = $cell['v'];

                if ($formula !== null) {
                    $cellsXml .= '<c r="'.$ref.'" s="'.$style.'"><f>'.$this->esc($formula).'</f><v>'.(is_numeric($val) ? $val : 0).'</v></c>';

                    continue;
                }

                if (is_int($val)) {
                    $cellsXml .= '<c r="'.$ref.'" s="'.$style.'"><v>'.$val.'</v></c>';

                    continue;
                }

                $text = (string) $val;
                if ($text === '') {
                    $cellsXml .= '<c r="'.$ref.'" s="'.$style.'"/>';

                    continue;
                }

                $cellsXml .= '<c r="'.$ref.'" t="inlineStr" s="'.$style.'"><is><t xml:space="preserve">'
                    .$this->esc($text).'</t></is></c>';
            }
            $rowsXml .= '<row r="'.$r.'">'.$cellsXml.'</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .$viewsXml
            .($colsXml !== '' ? '<cols>'.$colsXml.'</cols>' : '')
            .'<sheetData>'.$rowsXml.'</sheetData>'
            .'</worksheet>';
    }

    private function buildStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0"/></numFmts>'
            .'<fonts count="6">'
            .'<font><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="12"/><color rgb="FF09103A"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FF991B1B"/><name val="Calibri"/></font>'
            .'<font><sz val="11"/><color rgb="FF475569"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="6">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFF6600"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFFFF00"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFEE2E2"/><bgColor indexed="64"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="3">'
            .'<border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border><left style="thin"><color rgb="FF334155"/></left><right style="thin"><color rgb="FF334155"/></right><top style="thin"><color rgb="FF334155"/></top><bottom style="thin"><color rgb="FF334155"/></bottom><diagonal/></border>'
            .'<border><left style="thin"><color rgb="FF0F172A"/></left><right style="thin"><color rgb="FF0F172A"/></right><top style="medium"><color rgb="FF0F172A"/></top><bottom style="medium"><color rgb="FF0F172A"/></bottom><diagonal/></border>'
            .'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="18">'
            // 0: default
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            // 1: title
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            // 2: subtitle
            .'<xf numFmtId="0" fontId="5" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            // 3: bold
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            // 4: table header center
            .'<xf numFmtId="0" fontId="1" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 5: table header left
            .'<xf numFmtId="0" fontId="1" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 6: cell left
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 7: cell center
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 8: cell number
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 9: total label
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 10: total number
            .'<xf numFmtId="164" fontId="1" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 11: orange subtotal num (#FF6600)
            .'<xf numFmtId="164" fontId="1" fillId="2" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 12: orange banner header (#FF6600)
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 13: yellow late cell (#FFFF00)
            .'<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 14: yellow late center bold (#FFFF00)
            .'<xf numFmtId="0" fontId="1" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 15: rose absent cell (#FEE2E2)
            .'<xf numFmtId="0" fontId="4" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 16: plain number (summary table)
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 17: plain bold number (summary grand total)
            .'<xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            .'</cellXfs></styleSheet>';
    }

    private function col(int $i): string
    {
        $s = '';
        for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26).$s;
        }

        return $s;
    }

    private function esc(string $s): string
    {
        $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $s) ?? '';

        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
