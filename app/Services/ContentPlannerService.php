<?php

namespace App\Services;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerLog;
use App\Models\User;
use App\Models\UserPermission;
use App\Support\SpreadsheetReader;
use App\Support\XlsxWriter;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Layanan Jadwal Konten & Content Planner di NOT.
 * Menggabungkan alur Kalender Posting (Sheet1) dan Content Planner (Sheet2/Sheet5)
 * dari template Excel tim konten, dengan hak lihat untuk semua staf di NOT dan
 * hak tambah/ubah/persetujuan/impor khusus Owner atau Karyawan berizin Admin.
 */
class ContentPlannerService
{
    public const TZ = 'Asia/Jakarta';

    /** @var list<string> */
    public const DEFAULT_CREATORS = [];

    /** @var array<string, string> */
    public const PRODUCTS = [
        'FW' => 'FW · Face Wash',
        'HC' => 'HC · Hair Cream',
        'SS' => 'SS · Sunshield Spray',
        'TS' => 'TS · Toner Serum',
        'AS' => 'AS · Acne Spot',
        'ALL PRODUCT' => 'ALL PRODUCT',
    ];

    /** @var list<string> */
    public const PLATFORMS = ['INSTAGRAM', 'TIKTOK', 'YT SHORT', 'FACEBOOK', 'SHOPPE'];

    /** @var list<string> */
    public const PILLARS = ['EDUKASI', 'ENGAGEMENT', 'BRANDING', 'SELLING', 'TESTIMONI', 'LIFESTYLE'];

    /** @var list<string> */
    public const CONTENT_TYPES = ['REEL', 'CAROUSEL', 'SINGLE PIC'];

    /** @var list<string> */
    public const STATUSES = ['SCHEDULED', 'SCHEDULE POST', 'BUTUH DIREVISI', 'SUDAH DIREVISI', 'POSTED'];

    /** @var list<string> */
    public const APPROVAL_STATUSES = ['APPROVED', 'BUTUH REVISI'];

    private const DAYS_ID = [
        0 => 'MINGGU',
        1 => 'SENIN',
        2 => 'SELASA',
        3 => 'RABU',
        4 => 'KAMIS',
        5 => 'JUMAT',
        6 => 'SABTU',
    ];

    private const MONTHS_ID = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    /** @return array<string, mixed> */
    public function pageData(array $filters, bool $canEdit): array
    {
        $month = (string) ($filters['month'] ?? 'all');
        if ($month !== 'all' && preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            $month = 'all';
        }
        $creator = trim((string) ($filters['creator'] ?? 'all'));
        $status = trim((string) ($filters['status'] ?? 'all'));
        $approval = trim((string) ($filters['approval'] ?? 'all'));
        $search = trim((string) ($filters['search'] ?? ''));

        $allItems = ContentPlannerItem::query()
            ->with(['creator:id,name', 'updater:id,name', 'approver:id,name'])
            ->orderByRaw('post_date IS NULL')
            ->orderByDesc('post_date')
            ->orderByRaw('work_date IS NULL')
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->get();

        $availableMonths = $allItems
            ->pluck('post_date')
            ->filter()
            ->map(fn (CarbonImmutable|\Carbon\CarbonInterface $d): string => $d->format('Y-m'))
            ->countBy()
            ->sortKeysDesc()
            ->map(function (int $count, string $ym): array {
                [$y, $m] = explode('-', $ym);
                $label = (self::MONTHS_ID[(int) $m] ?? $m).' '.$y;

                return ['value' => $ym, 'label' => "{$label} ({$count})", 'count' => $count];
            })
            ->values()
            ->all();

        $filtered = $allItems->filter(function (ContentPlannerItem $item) use ($month, $creator, $status, $approval, $search): bool {
            if ($month !== 'all') {
                if ($item->post_date?->format('Y-m') !== $month) {
                    return false;
                }
            }
            if ($creator !== '' && $creator !== 'all') {
                if (mb_strtoupper(trim((string) $item->creator_name)) !== mb_strtoupper(trim($creator))) {
                    return false;
                }
            }
            if ($status !== '' && $status !== 'all') {
                if (strtoupper((string) $item->status) !== strtoupper($status)) {
                    return false;
                }
            }
            if ($approval !== '' && $approval !== 'all') {
                if ($approval === 'PENDING' && $item->approval_status !== null && $item->approval_status !== '') {
                    return false;
                }
                if ($approval !== 'PENDING' && strtoupper((string) $item->approval_status) !== strtoupper($approval)) {
                    return false;
                }
            }
            if ($search !== '') {
                $needle = mb_strtolower($search);
                $hay = mb_strtolower(implode(' ', [
                    (string) $item->title,
                    (string) $item->creator_name,
                    (string) $item->hook,
                    (string) $item->key_message,
                    (string) $item->script_text,
                    (string) $item->caption,
                    (string) $item->note,
                    implode(' ', (array) $item->products),
                    implode(' ', (array) $item->platforms),
                ]));
                if (! str_contains($hay, $needle)) {
                    return false;
                }
            }

            return true;
        })->values();

        $karyawanCreators = User::query()
            ->where('role', UserRole::Karyawan->value)
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name')
            ->map(fn (string $n): string => trim($n))
            ->filter()
            ->unique(fn (string $n): string => mb_strtoupper($n))
            ->values()
            ->all();

        $creatorSet = $karyawanCreators;

        $recap = $this->buildCreatorRecap($allItems, $creatorSet);

        $calendarMonth = $month !== 'all'
            ? $month
            : ($availableMonths[0]['value'] ?? CarbonImmutable::now(self::TZ)->format('Y-m'));

        $logs = ContentPlannerLog::query()
            ->with('user:id,name')
            ->latest('id')
            ->limit(40)
            ->get()
            ->map(fn (ContentPlannerLog $l): array => [
                'id' => $l->id,
                'action' => $l->action,
                'summary' => $l->summary,
                'affected_date' => $l->affected_date?->toDateString(),
                'actor' => $l->user?->name ?? 'Sistem',
                'at' => $l->created_at?->timezone(self::TZ)->format('d M H:i'),
            ])
            ->all();

        // Skor analisis AI terakhir per jadwal, satu kueri untuk semua kartu.
        $badges = app(ContentPlannerLinkService::class)->badges($filtered->pluck('id'));

        return [
            'can_edit' => $canEdit,
            'today' => CarbonImmutable::now(self::TZ)->toDateString(),
            'calendar_month' => $calendarMonth,
            'editors' => $this->editors(),
            'options' => [
                'creators' => $creatorSet,
                'products' => collect(self::PRODUCTS)->map(fn (string $label, string $code): array => [
                    'code' => $code,
                    'label' => $label,
                ])->values()->all(),
                'platforms' => self::PLATFORMS,
                'pillars' => self::PILLARS,
                'content_types' => self::CONTENT_TYPES,
                'statuses' => self::STATUSES,
                'approval_statuses' => self::APPROVAL_STATUSES,
            ],
            'filters' => [
                'month' => $month,
                'creator' => $creator !== '' ? $creator : 'all',
                'status' => $status !== '' ? $status : 'all',
                'approval' => $approval !== '' ? $approval : 'all',
                'search' => $search,
                'available_months' => $availableMonths,
            ],
            'summary' => [
                'total' => $allItems->count(),
                'filtered' => $filtered->count(),
                'posted' => $allItems->where('status', 'POSTED')->count(),
                'scheduled' => $allItems->whereIn('status', ['SCHEDULED', 'SCHEDULE POST'])->count(),
                'need_revision' => $allItems->filter(fn (ContentPlannerItem $i): bool => $i->status === 'BUTUH DIREVISI' || $i->approval_status === 'BUTUH REVISI')->count(),
                'approved' => $allItems->where('approval_status', 'APPROVED')->count(),
                'pending_approval' => $allItems->filter(fn (ContentPlannerItem $i): bool => $i->approval_status === null || $i->approval_status === '')->count(),
            ],
            'creator_recap' => $recap,
            'items' => $filtered->map(fn (ContentPlannerItem $item): array => $this->present($item, $badges[$item->id] ?? null))->values()->all(),
            'logs' => $logs,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function createItem(array $data, User $actor): ContentPlannerItem
    {
        $attrs = $this->normalizeAttributes($data);
        $attrs['created_by'] = $actor->id;
        $attrs['updated_by'] = $actor->id;
        $attrs['source_sheet'] = $attrs['source_sheet'] ?? 'manual';
        if ($attrs['approval_status'] === 'APPROVED') {
            $attrs['approved_by'] = $actor->id;
            $attrs['approved_at'] = now();
        }

        $item = ContentPlannerItem::query()->create($attrs);
        $this->log($actor, 'create', $item->id, 'Tambah jadwal konten: '.Str::limit($item->title, 120), $item->post_date?->toDateString());

        return $item;
    }

    /** @param  array<string, mixed>  $data */
    public function updateItem(ContentPlannerItem $item, array $data, User $actor): ContentPlannerItem
    {
        $attrs = $this->normalizeAttributes($data, $item);
        $attrs['updated_by'] = $actor->id;
        if (($attrs['approval_status'] ?? null) === 'APPROVED' && $item->approval_status !== 'APPROVED') {
            $attrs['approved_by'] = $actor->id;
            $attrs['approved_at'] = now();
        }

        $item->update($attrs);
        $this->log($actor, 'update', $item->id, 'Perbarui jadwal konten: '.Str::limit($item->title, 120), $item->post_date?->toDateString());

        return $item->fresh();
    }

    /** @param  array<string, mixed>  $data */
    public function updateStatus(ContentPlannerItem $item, array $data, User $actor): ContentPlannerItem
    {
        $updates = ['updated_by' => $actor->id];
        $parts = [];

        if (array_key_exists('status', $data) && $data['status'] !== null && $data['status'] !== '') {
            $updates['status'] = strtoupper((string) $data['status']);
            $parts[] = 'Status -> '.$updates['status'];
        }
        if (array_key_exists('approval_status', $data)) {
            $val = $data['approval_status'] !== null && $data['approval_status'] !== ''
                ? strtoupper((string) $data['approval_status'])
                : null;
            $updates['approval_status'] = $val;
            if ($val === 'APPROVED') {
                $updates['approved_by'] = $actor->id;
                $updates['approved_at'] = now();
            }
            $parts[] = 'Approval -> '.($val ?? 'Menunggu');
        }
        if (array_key_exists('revision_notes', $data)) {
            $updates['revision_notes'] = trim((string) ($data['revision_notes'] ?? '')) ?: null;
        }
        if (array_key_exists('post_link', $data) && trim((string) ($data['post_link'] ?? '')) !== '') {
            $updates['post_link'] = trim((string) $data['post_link']);
        }
        if (array_key_exists('video_link', $data) && trim((string) ($data['video_link'] ?? '')) !== '') {
            $updates['video_link'] = trim((string) $data['video_link']);
        }

        $item->update($updates);
        $this->log(
            $actor,
            array_key_exists('approval_status', $updates) ? 'approve' : 'status',
            $item->id,
            Str::limit($item->title, 80).' ('.($parts ? implode(', ', $parts) : 'Diperbarui').')',
            $item->post_date?->toDateString()
        );

        return $item->fresh();
    }

    public function deleteItem(ContentPlannerItem $item, User $actor): void
    {
        $title = Str::limit($item->title, 120);
        $date = $item->post_date?->toDateString();
        $id = $item->id;
        $item->delete();
        $this->log($actor, 'delete', $id, 'Hapus jadwal konten: '.$title, $date);
    }

    /**
     * Impor file Excel (.xlsx) atau CSV format CALENDAR PLANNER FAHMI.xlsx
     * (mendukung sheet Kalender Posting maupun sheet Content Planner dalam satu file).
     *
     * @return array{imported: int, skipped: int, calendar_count: int, planner_count: int}
     */
    public function importSpreadsheet(UploadedFile|string $file, ?User $actor = null, bool $replace = false): array
    {
        $sheets = [];
        if ($file instanceof UploadedFile) {
            $ext = strtolower($file->getClientOriginalExtension());
            $path = (string) $file->getRealPath();
            if ($ext === 'xlsx' || ($path !== '' && str_starts_with((string) file_get_contents($path, false, null, 0, 4), "PK\x03\x04"))) {
                $sheets = SpreadsheetReader::xlsxSheets($file, firstOnly: false);
            } else {
                $sheets = [['name' => 'CSV', 'rows' => SpreadsheetReader::rows($file)]];
            }
        } else {
            if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'xlsx') {
                $sheets = SpreadsheetReader::xlsxSheets($file, firstOnly: false);
            } else {
                $sheets = [['name' => 'CSV', 'rows' => SpreadsheetReader::csvRows((string) file_get_contents($file))]];
            }
        }

        $calendarRows = [];
        $plannerRows = [];

        foreach ($sheets as $sheet) {
            $rows = $sheet['rows'] ?? [];
            if ($rows === []) {
                continue;
            }
            $type = $this->detectSheetType($rows);
            if ($type === 'calendar') {
                $calendarRows = array_merge($calendarRows, $this->extractCalendarSheetRows($rows));
            } elseif ($type === 'planner') {
                foreach ($this->extractPlannerSheetRows($rows) as $row) {
                    $plannerRows[$row['_dedup']] = $row;
                }
            }
        }

        $imported = 0;
        $skipped = 0;
        $calCount = 0;
        $planCount = 0;

        DB::transaction(function () use ($replace, $calendarRows, $plannerRows, $actor, &$imported, &$skipped, &$calCount, &$planCount): void {
            if ($replace) {
                ContentPlannerItem::query()->delete();
            }

            $existingKeys = ContentPlannerItem::query()
                ->get(['source_sheet', 'post_date', 'title', 'post_link', 'hook'])
                ->mapWithKeys(function (ContentPlannerItem $it): array {
                    $k1 = ($it->source_sheet ?? '').'|'.($it->post_date?->toDateString() ?? '').'|'.mb_strtolower(trim($it->title));

                    return [$k1 => true];
                })
                ->all();

            foreach (array_merge($calendarRows, array_values($plannerRows)) as $raw) {
                unset($raw['_dedup']);
                $source = (string) ($raw['source_sheet'] ?? 'planner');
                $postDate = $raw['post_date'] ?? null;
                $title = (string) ($raw['title'] ?? 'Konten tanpa judul');
                $dupKey = $source.'|'.($postDate ?? '').'|'.mb_strtolower(trim($title));

                if (! $replace && isset($existingKeys[$dupKey])) {
                    $skipped++;
                    continue;
                }

                $attrs = $this->normalizeAttributes($raw);
                $attrs['created_by'] = $actor?->id;
                $attrs['updated_by'] = $actor?->id;
                if (($attrs['approval_status'] ?? null) === 'APPROVED' && $actor !== null) {
                    $attrs['approved_by'] = $actor->id;
                    $attrs['approved_at'] = now();
                }

                ContentPlannerItem::query()->create($attrs);
                $existingKeys[$dupKey] = true;
                $imported++;
                if ($source === 'calendar') {
                    $calCount++;
                } else {
                    $planCount++;
                }
            }

            if ($actor !== null) {
                $this->log(
                    $actor,
                    'import',
                    null,
                    "Impor Excel Content Planner: {$imported} item masuk ({$calCount} Kalender Posting, {$planCount} Brief Planner), {$skipped} duplikat dilewati.",
                    null
                );
            }
        });

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'calendar_count' => $calCount,
            'planner_count' => $planCount,
        ];
    }

    public function exportXlsx(): BinaryFileResponse
    {
        $writer = new XlsxWriter('Jadwal Konten');
        $writer->header([
            'DATE POST',
            'HARI',
            'JAM TAYANG (WIB)',
            'DATE PENGERJAAN',
            'CREATOR',
            'KONTEN / JUDUL',
            'PRODUK',
            'PLATFORM',
            'CONTENT PILAR',
            'CONTENT TYPE',
            'HOOK',
            'KEY MESSAGE',
            'CTA (Call To Action)',
            'SCRIPT',
            'VISUAL REFERENCE',
            'VOICE OVER',
            'ASSET NEEDED',
            'APPROVAL STATUS',
            'REVISI NOTES',
            'CAPTION',
            'LINK VIDEO',
            'LINK POST',
            'STATUS',
            'NOTE',
        ]);

        ContentPlannerItem::query()
            ->orderByRaw('post_date IS NULL')
            ->orderBy('post_date')
            ->orderBy('id')
            ->each(function (ContentPlannerItem $it) use ($writer): void {
                $writer->row([
                    $it->post_date?->toDateString() ?? '',
                    $this->hariIndonesia($it->post_date),
                    (string) ($it->post_time ?? ''),
                    $it->work_date?->toDateString() ?? '',
                    (string) ($it->creator_name ?? ''),
                    $it->title,
                    implode(', ', (array) $it->products),
                    implode(', ', (array) $it->platforms),
                    implode(', ', (array) $it->content_pillars),
                    $it->content_type,
                    (string) ($it->hook ?? ''),
                    (string) ($it->key_message ?? ''),
                    (string) ($it->cta ?? ''),
                    (string) ($it->script_text ?? ''),
                    (string) ($it->visual_reference ?? ''),
                    (string) ($it->voice_over ?? ''),
                    (string) ($it->asset_needed ?? ''),
                    (string) ($it->approval_status ?? ''),
                    (string) ($it->revision_notes ?? ''),
                    (string) ($it->caption ?? ''),
                    (string) ($it->video_link ?? ''),
                    (string) ($it->post_link ?? ''),
                    $it->status,
                    (string) ($it->note ?? ''),
                ]);
            });

        $date = CarbonImmutable::now(self::TZ)->format('Y-m-d');

        return $writer->download("jadwal-konten-junso-{$date}.xlsx");
    }

    /** Nama Owner dan karyawan yang diberi izin Buat jadwal konten. */
    public function editors(): array
    {
        $granted = UserPermission::query()->where('permission', Permission::ContentPlannerManage->value)->pluck('user_id');

        return User::query()->where('is_active', true)
            ->where(fn ($q) => $q->where('role', UserRole::Owner->value)
                ->orWhere(fn ($k) => $k->where('role', UserRole::Karyawan->value)->whereIn('id', $granted)))
            ->orderByRaw("case when role = 'owner' then 0 else 1 end")->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'is_owner' => $u->userRole() === UserRole::Owner,
            ])
            ->all();
    }

    /** @return array<string, mixed> */
    /** @param  array{status: string, skor: ?int, rencana: ?int}|null  $analysis */
    private function present(ContentPlannerItem $item, ?array $analysis = null): array
    {
        return [
            'id' => $item->id,
            'post_date' => $item->post_date?->toDateString(),
            'post_time' => $item->post_time,
            'hari' => $this->hariIndonesia($item->post_date),
            'work_date' => $item->work_date?->toDateString(),
            'creator_name' => $item->creator_name,
            'title' => $item->title,
            'products' => array_values((array) $item->products),
            'platforms' => array_values((array) $item->platforms),
            'content_pillars' => array_values((array) $item->content_pillars),
            'content_type' => $item->content_type ?: 'REEL',
            'hook' => $item->hook,
            'key_message' => $item->key_message,
            'cta' => $item->cta,
            'script_text' => $item->script_text,
            'visual_reference' => $item->visual_reference,
            'voice_over' => $item->voice_over,
            'asset_needed' => $item->asset_needed,
            'approval_status' => $item->approval_status,
            'revision_notes' => $item->revision_notes,
            'caption' => $item->caption,
            'video_link' => $item->video_link,
            'post_link' => $item->post_link,
            'link_source' => $item->link_source,
            'analysis' => $analysis,
            'status' => $item->status ?: 'SCHEDULED',
            'note' => $item->note,
            'source_sheet' => $item->source_sheet,
            'created_by_name' => $item->creator?->name,
            'created_at' => $item->created_at?->timezone(self::TZ)->format('d M Y H:i'),
            'updated_by_name' => $item->updater?->name,
            'approved_by_name' => $item->approver?->name,
            'approved_at' => $item->approved_at?->timezone(self::TZ)->format('d M Y H:i'),
            'updated_at' => $item->updated_at?->timezone(self::TZ)->format('d M Y H:i'),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ContentPlannerItem>  $items
     * @param  list<string>  $creators
     * @return list<array<string, mixed>>
     */
    private function buildCreatorRecap($items, array $creators): array
    {
        $rows = [];
        $seenUpper = [];

        foreach ($creators as $c) {
            $upper = mb_strtoupper(trim($c));
            $seenUpper[$upper] = true;
            $mine = $items->filter(fn (ContentPlannerItem $i): bool => mb_strtoupper(trim((string) $i->creator_name)) === $upper);
            $done = $mine->where('status', 'POSTED')->count();
            $total = $mine->count();
            $rows[] = [
                'creator' => $c,
                'done_post' => $done,
                'draft_post' => $total - $done,
                'approved' => $mine->where('approval_status', 'APPROVED')->count(),
                'need_revision' => $mine->filter(fn (ContentPlannerItem $i): bool => $i->status === 'BUTUH DIREVISI' || $i->approval_status === 'BUTUH REVISI')->count(),
                'total' => $total,
            ];
        }

        // Tetap tampilkan nama creator lama dari impor Excel jika masih memiliki item.
        foreach ($items->pluck('creator_name')->filter()->map(fn (string $n): string => trim($n))->unique(fn (string $n): string => mb_strtoupper($n)) as $extra) {
            $upper = mb_strtoupper($extra);
            if (isset($seenUpper[$upper])) {
                continue;
            }
            $seenUpper[$upper] = true;
            $mine = $items->filter(fn (ContentPlannerItem $i): bool => mb_strtoupper(trim((string) $i->creator_name)) === $upper);
            $done = $mine->where('status', 'POSTED')->count();
            $total = $mine->count();
            $rows[] = [
                'creator' => $extra,
                'done_post' => $done,
                'draft_post' => $total - $done,
                'approved' => $mine->where('approval_status', 'APPROVED')->count(),
                'need_revision' => $mine->filter(fn (ContentPlannerItem $i): bool => $i->status === 'BUTUH DIREVISI' || $i->approval_status === 'BUTUH REVISI')->count(),
                'total' => $total,
            ];
        }

        $unassigned = $items->filter(fn (ContentPlannerItem $i): bool => trim((string) $i->creator_name) === '');
        if ($unassigned->isNotEmpty()) {
            $done = $unassigned->where('status', 'POSTED')->count();
            $rows[] = [
                'creator' => 'BELUM DITENTUKAN (PLANNER)',
                'done_post' => $done,
                'draft_post' => $unassigned->count() - $done,
                'approved' => $unassigned->where('approval_status', 'APPROVED')->count(),
                'need_revision' => $unassigned->filter(fn (ContentPlannerItem $i): bool => $i->status === 'BUTUH DIREVISI' || $i->approval_status === 'BUTUH REVISI')->count(),
                'total' => $unassigned->count(),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeAttributes(array $data, ?ContentPlannerItem $existing = null): array
    {
        $title = trim((string) ($data['title'] ?? $existing?->title ?? ''));
        $hook = $this->nullableText($data['hook'] ?? $existing?->hook ?? null);
        if ($title === '' && $hook !== null) {
            $firstLine = trim((string) preg_split('/\r?\n/', $hook)[0]);
            $title = Str::limit($firstLine, 180);
        }
        if ($title === '') {
            $title = 'Konten terjadwal';
        }

        $creator = trim((string) ($data['creator_name'] ?? $existing?->creator_name ?? ''));

        $products = $this->normalizeMulti($data['products'] ?? $existing?->products ?? []);
        $platforms = $this->normalizeMulti($data['platforms'] ?? $existing?->platforms ?? [], true);
        $pillars = $this->normalizeMulti($data['content_pillars'] ?? $existing?->content_pillars ?? []);

        $contentType = strtoupper(trim((string) ($data['content_type'] ?? $existing?->content_type ?? 'REEL')));
        if ($contentType === '') {
            $contentType = 'REEL';
        }

        $status = strtoupper(trim((string) ($data['status'] ?? $existing?->status ?? 'SCHEDULED')));
        if (! in_array($status, self::STATUSES, true)) {
            $status = $status === 'DONE' ? 'POSTED' : 'SCHEDULED';
        }

        $approvalRaw = array_key_exists('approval_status', $data)
            ? strtoupper(trim((string) ($data['approval_status'] ?? '')))
            : (string) ($existing?->approval_status ?? '');
        $approval = in_array($approvalRaw, self::APPROVAL_STATUSES, true) ? $approvalRaw : null;

        return [
            'post_date' => $this->parseDateValue($data['post_date'] ?? $existing?->post_date?->toDateString() ?? null),
            'post_time' => $this->parseTimeValue($data['post_time'] ?? $existing?->post_time ?? null),
            'work_date' => $this->parseDateValue($data['work_date'] ?? $existing?->work_date?->toDateString() ?? null),
            'creator_name' => $creator !== '' ? mb_substr($creator, 0, 80) : null,
            'title' => mb_substr($title, 0, 200),
            'products' => $products,
            'platforms' => $platforms,
            'content_pillars' => $pillars,
            'content_type' => mb_substr($contentType, 0, 32),
            'hook' => $hook,
            'key_message' => $this->nullableText($data['key_message'] ?? $existing?->key_message ?? null),
            'cta' => $this->nullableText($data['cta'] ?? $existing?->cta ?? null),
            'script_text' => $this->nullableText($data['script_text'] ?? $existing?->script_text ?? null),
            'visual_reference' => $this->nullableText($data['visual_reference'] ?? $existing?->visual_reference ?? null),
            'voice_over' => $this->nullableText($data['voice_over'] ?? $existing?->voice_over ?? null),
            'asset_needed' => $this->nullableText($data['asset_needed'] ?? $existing?->asset_needed ?? null),
            'approval_status' => $approval,
            'revision_notes' => $this->nullableText($data['revision_notes'] ?? $existing?->revision_notes ?? null),
            'caption' => $this->nullableText($data['caption'] ?? $existing?->caption ?? null),
            'video_link' => $this->nullableText($data['video_link'] ?? $existing?->video_link ?? null),
            'post_link' => $this->nullableText($data['post_link'] ?? $existing?->post_link ?? null),
            'status' => $status,
            'note' => $this->nullableText($data['note'] ?? $existing?->note ?? null),
            'source_sheet' => $data['source_sheet'] ?? $existing?->source_sheet ?? 'manual',
        ];
    }

    /** @return list<string> */
    private function normalizeMulti(mixed $value, bool $normalizePlatform = false): array
    {
        $parts = is_array($value)
            ? $value
            : preg_split('/\s*[,;]\s*/', (string) $value);

        $out = [];
        foreach ((array) $parts as $p) {
            $clean = strtoupper(trim((string) $p));
            if ($clean === '' || $clean === '-') {
                continue;
            }
            if ($normalizePlatform && $clean === 'SHOPEE') {
                $clean = 'SHOPPE';
            }
            if (! in_array($clean, $out, true)) {
                $out[] = $clean;
            }
        }

        return $out;
    }

    private function nullableText(mixed $val): ?string
    {
        $t = trim((string) ($val ?? ''));

        return ($t === '' || $t === '-') ? null : $t;
    }

    /** @param  list<list<string>>  $rows */
    private function detectSheetType(array $rows): ?string
    {
        foreach (array_slice($rows, 0, 5) as $row) {
            $upper = array_map(fn (string $v): string => strtoupper(trim($v)), $row);
            if (in_array('TANGGAL', $upper, true) && in_array('CREATOR', $upper, true)) {
                return 'calendar';
            }
            if (in_array('HOOK', $upper, true) && (in_array('CONTENT PILAR', $upper, true) || in_array('SCRIPT LINK', $upper, true))) {
                return 'planner';
            }
        }

        return null;
    }

    /**
     * @param  list<list<string>>  $rows
     * @return list<array<string, mixed>>
     */
    private function extractCalendarSheetRows(array $rows): array
    {
        $headerIdx = null;
        $colMap = [];
        foreach (array_slice($rows, 0, 6) as $idx => $row) {
            $upper = array_map(fn (string $v): string => strtoupper(trim($v)), $row);
            if (in_array('TANGGAL', $upper, true) && in_array('CREATOR', $upper, true)) {
                $headerIdx = $idx;
                foreach ($upper as $col => $name) {
                    if ($name !== '' && ! isset($colMap[$name])) {
                        $colMap[$name] = $col;
                    }
                }
                break;
            }
        }
        if ($headerIdx === null) {
            return [];
        }

        $get = fn (array $r, string $col): string => trim((string) ($r[$colMap[$col] ?? -1] ?? ''));
        $items = [];
        $lastDate = null;

        for ($i = $headerIdx + 1; $i < count($rows); $i++) {
            $r = $rows[$i];
            $rawDate = $get($r, 'TANGGAL');
            $parsedDate = $this->parseDateValue($rawDate);
            if ($parsedDate !== null) {
                $lastDate = $parsedDate;
            }

            $creator = $get($r, 'CREATOR');
            $konten = $get($r, 'KONTEN');
            $postTime = $this->parseTimeValue($get($r, 'JAM TAYANG (WIB)') ?: $get($r, 'JAM TAYANG') ?: $get($r, 'JAM') ?: $get($r, 'WAKTU'));
            $product = $get($r, 'PRODUCT');
            $platform = $get($r, 'PLATFORM');
            $videoLink = $get($r, 'LINK VIDEO');
            $postLink = $get($r, 'LINK POST');
            $status = strtoupper($get($r, 'STATUS'));
            $note = $get($r, 'NOTE');

            // Baris template kosong yang hanya berisi tanggal + hari + platform bawaan dilewati.
            $hasRealContent = $creator !== '' || $konten !== '' || $videoLink !== '' || $postLink !== '';
            if (! $hasRealContent) {
                continue;
            }

            $title = $konten !== ''
                ? $konten
                : ($product !== '' ? "Konten {$product}".($creator !== '' ? " ({$creator})" : '') : "Konten {$creator}");

            $items[] = [
                'source_sheet' => 'calendar',
                'post_date' => $parsedDate ?? $lastDate,
                'post_time' => $postTime,
                'creator_name' => $creator,
                'title' => $title,
                'products' => $product,
                'platforms' => $platform,
                'video_link' => $videoLink,
                'post_link' => $postLink,
                'status' => $status !== '' ? $status : ($postLink !== '' ? 'POSTED' : 'SCHEDULED'),
                'note' => $note,
                '_dedup' => 'cal|'.$i,
            ];
        }

        return $items;
    }

    /**
     * @param  list<list<string>>  $rows
     * @return list<array<string, mixed>>
     */
    private function extractPlannerSheetRows(array $rows): array
    {
        $headerIdx = null;
        $colMap = [];
        foreach (array_slice($rows, 0, 5) as $idx => $row) {
            $upper = array_map(fn (string $v): string => preg_replace('/\s+/', ' ', strtoupper(trim($v))) ?? '', $row);
            if (in_array('HOOK', $upper, true) && in_array('CONTENT PILAR', $upper, true)) {
                $headerIdx = $idx;
                foreach ($upper as $col => $name) {
                    if ($name !== '' && ! isset($colMap[$name])) {
                        $colMap[$name] = $col;
                    }
                }
                break;
            }
        }
        if ($headerIdx === null) {
            return [];
        }

        $getAny = function (array $r, array $candidates) use ($colMap): string {
            foreach ($candidates as $name) {
                if (isset($colMap[$name])) {
                    return trim((string) ($r[$colMap[$name]] ?? ''));
                }
            }

            return '';
        };

        $items = [];
        for ($i = $headerIdx + 1; $i < count($rows); $i++) {
            $r = $rows[$i];
            $hook = $getAny($r, ['HOOK']);
            $keyMsg = $getAny($r, ['KEY MASSAGE', 'KEY MESSAGE']);
            $cta = $getAny($r, ['CTA (CALL TO ACTION)', 'CTA']);
            $script = $getAny($r, ['SCRIPT LINK', 'SCRIPT']);
            $visual = $getAny($r, ['VISUAL REFERENCE']);
            $vo = $getAny($r, ['VOICE OVER']);
            $caption = $getAny($r, ['CAPTION']);
            $postLink = $getAny($r, ['LINK POST']);

            if ($hook === '' && $keyMsg === '' && $script === '' && $visual === '' && $postLink === '') {
                continue;
            }

            $postDate = $this->parseDateValue($getAny($r, ['DATE POST']));
            $postTime = $this->parseTimeValue($getAny($r, ['JAM TAYANG (WIB)', 'JAM TAYANG', 'JAM', 'WAKTU', 'TIME POST']));
            $workDate = $this->parseDateValue($getAny($r, ['DATE PENGERJAAN']));
            $approval = strtoupper($getAny($r, ['APPROVAL STATUS']));
            $status = strtoupper($getAny($r, ['STATUS']));
            if ($status === '') {
                if ($postLink !== '') {
                    $status = 'POSTED';
                } elseif ($approval === 'BUTUH REVISI') {
                    $status = 'BUTUH DIREVISI';
                } else {
                    $status = 'SCHEDULE POST';
                }
            }

            $firstHook = trim((string) preg_split('/\r?\n/', $hook !== '' ? $hook : ($keyMsg !== '' ? $keyMsg : $script))[0]);
            $dedupKey = 'plan|'.($visual !== '' ? $visual : mb_strtolower(Str::limit($firstHook, 120)));

            $items[] = [
                'source_sheet' => 'planner',
                'post_date' => $postDate,
                'post_time' => $postTime,
                'work_date' => $workDate,
                'platforms' => $getAny($r, ['PLATFORM']),
                'content_pillars' => $getAny($r, ['CONTENT PILAR']),
                'content_type' => $getAny($r, ['CONTENT TYPE']) ?: 'REEL',
                'products' => $getAny($r, ['PRODUK', 'PRODUCT']),
                'title' => Str::limit($firstHook !== '' ? $firstHook : 'Brief Konten Planner', 180),
                'hook' => $hook,
                'key_message' => $keyMsg,
                'cta' => $cta,
                'script_text' => $script,
                'visual_reference' => $visual,
                'voice_over' => $vo,
                'asset_needed' => $getAny($r, ['ASSET NEEDED', 'ASSET NEDEED']),
                'approval_status' => $approval,
                'revision_notes' => $getAny($r, ['REVISI NOTES']),
                'caption' => $caption,
                'post_link' => $postLink,
                'status' => $status,
                '_dedup' => $dedupKey,
            ];
        }

        return $items;
    }

    private function parseTimeValue(?string $raw): ?string
    {
        $raw = trim((string) ($raw ?? ''));
        if ($raw === '') {
            return null;
        }
        $normalized = str_replace('.', ':', $raw);
        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $normalized, $m) === 1) {
            $h = (int) $m[1];
            $i = (int) $m[2];
            if ($h >= 0 && $h <= 23 && $i >= 0 && $i <= 59) {
                return sprintf('%02d:%02d', $h, $i);
            }
        }

        return null;
    }

    private function parseDateValue(?string $raw): ?string
    {
        $raw = trim((string) ($raw ?? ''));
        if ($raw === '') {
            return null;
        }
        if (is_numeric($raw)) {
            $serial = (int) floor((float) $raw);
            if ($serial >= 30000 && $serial <= 80000) {
                return CarbonImmutable::create(1899, 12, 30, 0, 0, 0, self::TZ)
                    ->addDays($serial)
                    ->toDateString();
            }
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            return $raw;
        }
        foreach (['d/m/Y', 'd-m-Y', 'Y/m/d', 'd M Y'] as $fmt) {
            try {
                return CarbonImmutable::createFromFormat("!{$fmt}", $raw, self::TZ)->toDateString();
            } catch (\Throwable) {
                // Coba format berikutnya.
            }
        }

        return null;
    }

    private function hariIndonesia(?\Carbon\CarbonInterface $date): string
    {
        if ($date === null) {
            return '-';
        }

        return self::DAYS_ID[(int) $date->dayOfWeek] ?? '-';
    }

    private function log(?User $actor, string $action, ?int $itemId, string $summary, ?string $date): void
    {
        ContentPlannerLog::query()->create([
            'user_id' => $actor?->id,
            'content_planner_item_id' => $itemId,
            'action' => $action,
            'summary' => mb_substr($summary, 0, 255),
            'affected_date' => $date,
        ]);
    }
}
