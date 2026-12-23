<?php

namespace App\Services\Assistant;

use App\Enums\Permission;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\AssistantAction;
use App\Models\AssistantReport;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\DailyTaskRead;
use App\Models\MasterSku;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Services\AccessRequestService;
use App\Services\InventoryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Aksi yang boleh diusulkan asisten.
 *
 * Asisten (aturan maupun AI) TIDAK PERNAH mengubah data secara langsung.
 * Ia hanya membuat usulan berstatus 'pending'. Usulan baru dijalankan saat
 * pengguna yang sama menekan ACC, dan izin perannya diperiksa ulang saat itu.
 *
 * Aksi yang ada (daftar tertutup):
 *  - send_note    : Owner mengirim NOT/tugas ke karyawan (boleh dengan lampiran).
 *  - review_task  : Owner meng-ACC (selesai) atau meminta revisi tugas karyawan.
 *  - report_admin : semua peran melaporkan masalah asisten ke Administrator.
 *  - request_access : semua peran meminta izin ubah data ke Administrator.
 *  - web_accept_payment, wa_group_reply, wa_group_announcement : Owner dan
 *    Administrator, dijalankan oleh AssistantStoreToolkit.
 */
class ActionService
{
    private const EXPIRES_HOURS = 24;

    public function __construct(
        private readonly FileService $files,
        private readonly AccessRequestService $access,
    ) {}

    // ---------------------------------------------------------------------
    // Pencarian karyawan berdasarkan nama
    // ---------------------------------------------------------------------

    /**
     * Karyawan aktif yang namanya paling cocok dengan teks.
     *
     * @return Collection<int, User>
     */
    public function findEmployees(string $text): Collection
    {
        $tokens = $this->tokens($text);
        $plain = ' '.implode(' ', $tokens).' ';
        if ($tokens === []) {
            return collect();
        }

        $scored = User::query()
            ->where('role', UserRole::Karyawan->value)
            ->where('is_active', true)
            ->get(['id', 'name', 'email'])
            ->map(function (User $u) use ($tokens, $plain): array {
                $nameTokens = $this->tokens((string) $u->name);
                $full = implode(' ', $nameTokens);
                $score = 0;

                if ($full !== '' && str_contains($plain, " {$full} ")) {
                    $score = 10;
                } else {
                    foreach ($nameTokens as $i => $nt) {
                        if (mb_strlen($nt) < 3) {
                            continue;
                        }
                        foreach ($tokens as $t) {
                            if ($t === $nt) {
                                $score += $i === 0 ? 4 : 3;
                            } elseif (mb_strlen($t) >= 4 && mb_strlen($nt) >= 4 && levenshtein($t, $nt) === 1) {
                                $score += 1; // salah ketik satu huruf
                            }
                        }
                    }
                }

                return ['user' => $u, 'score' => $score];
            })
            ->filter(fn (array $r): bool => $r['score'] > 0);

        $best = $scored->max('score');

        return $scored->where('score', $best)->pluck('user')->values();
    }

    /**
     * @return list<string>
     */
    private function tokens(string $s): array
    {
        $s = Str::lower(Str::ascii($s));
        $s = (string) preg_replace('/[^a-z0-9\s]/', ' ', $s);

        return array_values(array_filter(explode(' ', $s), fn ($t) => $t !== ''));
    }

    // ---------------------------------------------------------------------
    // Membuat usulan
    // ---------------------------------------------------------------------

    /**
     * @param  list<int>  $recipientIds
     * @param  list<string>  $fileIds
     */
    public function proposeNote(User $owner, array $recipientIds, string $title, string $description = '', string $priority = 'normal', ?string $date = null, ?string $dueTime = null, array $fileIds = []): AssistantAction
    {
        $this->requireOwner($owner, 'Hanya Owner yang bisa mengirim NOT ke karyawan.');

        $recipients = User::query()
            ->whereIn('id', $recipientIds)
            ->where('role', UserRole::Karyawan->value)
            ->where('is_active', true)
            ->get(['id', 'name']);
        if ($recipients->isEmpty()) {
            throw new InvalidArgumentException('Karyawan penerima tidak ditemukan atau tidak aktif. Gunakan cari_karyawan terlebih dahulu.');
        }

        $title = trim($title);
        $description = trim($description);
        if ($title === '' && $description === '' && $fileIds === []) {
            throw new InvalidArgumentException('Isi NOT masih kosong.');
        }
        if ($title === '') {
            $title = Str::limit(trim((string) preg_split('/\r?\n/', $description)[0]) ?: 'Tugas dengan lampiran', 75, '...');
        }

        $priority = in_array($priority, array_column(TaskPriority::cases(), 'value'), true) ? $priority : TaskPriority::Normal->value;
        $date = $this->validDate($date) ?? now('Asia/Jakarta')->toDateString();
        $dueTime = $dueTime !== null && preg_match('/^([01]?\d|2[0-3])[:.][0-5]\d$/', trim($dueTime)) ? str_replace('.', ':', trim($dueTime)) : null;
        $files = $this->files->owned($owner, $fileIds);

        return AssistantAction::query()->create([
            'user_id' => $owner->id,
            'type' => 'send_note',
            'payload' => [
                'recipients' => $recipients->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
                'title' => Str::limit($title, 180, ''),
                'description' => Str::limit($description, 3000, ''),
                'priority' => $priority,
                'task_date' => $date,
                'due_time' => $dueTime,
                'files' => $files->map(fn ($f) => ['id' => $f->id, 'name' => $f->name])->values()->all(),
            ],
        ]);
    }

    public function proposeReview(User $owner, int $taskId, string $decision, string $note = ''): AssistantAction
    {
        $this->requireOwner($owner, 'Hanya Owner yang bisa meng-ACC tugas.');

        $task = DailyTask::query()->visibleTo($owner)->with('assignee:id,name')->find($taskId);
        if ($task === null) {
            throw new InvalidArgumentException("Tugas #{$taskId} tidak ditemukan.");
        }
        $decision = $decision === 'revision' ? 'revision' : 'completed';

        return AssistantAction::query()->create([
            'user_id' => $owner->id,
            'type' => 'review_task',
            'payload' => [
                'task_id' => $task->id,
                'task_title' => $task->title,
                'assignee' => $task->assignee?->name,
                'current_status' => $task->status instanceof TaskStatus ? $task->status->value : (string) $task->status,
                'decision' => $decision,
                'note' => Str::limit(trim($note), 1500, ''),
            ],
        ]);
    }

    /**
     * @param  list<array{role: string, text: string}>  $transcript
     */
    public function proposeReport(User $user, string $message, ?string $page = null, array $transcript = []): AssistantAction
    {
        return AssistantAction::query()->create([
            'user_id' => $user->id,
            'type' => 'report_admin',
            'payload' => [
                'message' => Str::limit(trim($message) ?: 'Asisten tidak menjawab dengan benar.', 2000, ''),
                'page' => $page,
                'transcript' => array_slice($transcript, -12),
            ],
        ]);
    }

    /** Usulan minta izin ubah data ke Administrator (semua peran). */
    public function proposeAccess(User $user, Permission $permission, string $reason = ''): AssistantAction
    {
        if (! $permission->eligibleFor($user->userRole())) {
            throw new InvalidArgumentException("Izin \"{$permission->label()}\" tidak tersedia untuk peran {$user->userRole()->label()}.");
        }
        if ($user->hasPermission($permission)) {
            throw new InvalidArgumentException("Anda sudah punya izin \"{$permission->label()}\", tidak perlu minta akses lagi.");
        }

        return AssistantAction::query()->create([
            'user_id' => $user->id,
            'type' => 'request_access',
            'payload' => [
                'permission' => $permission->value,
                'permission_label' => $permission->label(),
                'reason' => Str::limit(trim($reason), 500, ''),
            ],
        ]);
    }

    /**
     * Usulan membuat Purchase Order (PO) restock di Gudang ERP (butuh ACC).
     */
    public function proposeRestockPo(
        User $user,
        ?string $skuQuery = null,
        int $qty = 0,
        string $supplierName = 'Supplier Utama JUNSO',
        ?string $expectedDate = null,
        string $note = '',
    ): AssistantAction {
        $this->requireWarehouseManager($user, 'Hanya Owner atau staf dengan izin Gudang (PO dan Stok Opname) yang bisa membuat Purchase Order.');

        $skuQuery = trim((string) $skuQuery);
        $items = [];

        if ($skuQuery !== '') {
            $sku = $this->findMasterSku($skuQuery);
            if ($sku === null) {
                throw new InvalidArgumentException("SKU atau produk \"{$skuQuery}\" tidak ditemukan di daftar stok aktif.");
            }
            $orderQty = $qty > 0 ? min(100000, $qty) : max(50, max(10, (int) $sku->safety_buffer * 3) - (int) $sku->stock_on_hand);
            $items[] = [
                'master_sku_id' => $sku->id,
                'sku' => $sku->sku,
                'name' => $sku->name,
                'qty_ordered' => max(1, $orderQty),
                'unit_cost' => (int) $sku->cost_price,
            ];
        } else {
            $lowSkus = MasterSku::query()
                ->where('is_active', true)
                ->where('is_sellable', true)
                ->where('is_bundle', false)
                ->whereColumn('stock_on_hand', '<=', 'safety_buffer')
                ->orderBy('stock_on_hand')
                ->limit(5)
                ->get();

            if ($lowSkus->isEmpty()) {
                throw new InvalidArgumentException('Tidak ada SKU dengan stok di bawah batas minimum saat ini. Sebutkan kode SKU atau nama produk jika tetap ingin membuat PO.');
            }

            foreach ($lowSkus as $sku) {
                $suggested = $qty > 0 ? min(100000, $qty) : max(30, max(50, (int) $sku->safety_buffer * 3) - (int) $sku->stock_on_hand);
                $items[] = [
                    'master_sku_id' => $sku->id,
                    'sku' => $sku->sku,
                    'name' => $sku->name,
                    'qty_ordered' => max(1, $suggested),
                    'unit_cost' => (int) $sku->cost_price,
                ];
            }
        }

        $totalCost = array_sum(array_map(fn (array $it): int => $it['qty_ordered'] * $it['unit_cost'], $items));
        $cleanSupplier = Str::limit(trim($supplierName) !== '' ? trim($supplierName) : 'Supplier Utama JUNSO', 150, '');
        $cleanDate = $this->validDate($expectedDate) ?? now('Asia/Jakarta')->addDays(7)->toDateString();

        return AssistantAction::query()->create([
            'user_id' => $user->id,
            'type' => 'create_restock_po',
            'payload' => [
                'supplier_name' => $cleanSupplier,
                'expected_date' => $cleanDate,
                'note' => Str::limit(trim($note) !== '' ? trim($note) : 'Draft PO restock disiapkan lewat Asisten AI.', 500, ''),
                'items' => $items,
                'total_cost' => $totalCost,
                'show_cost' => $user->userRole() === UserRole::Owner,
            ],
        ]);
    }

    /**
     * Usulan dorong stok aktual gudang untuk 1 SKU ke semua kanal marketplace & website (butuh ACC).
     */
    public function proposePushStock(User $user, string $skuQuery): AssistantAction
    {
        if (
            $user->userRole() !== UserRole::Owner
            && $user->userRole() !== UserRole::Administrator
            && ! $user->hasPermission(Permission::StockManage)
        ) {
            throw new InvalidArgumentException('Hanya Owner, Administrator, atau staf dengan izin Kelola Stok yang bisa mendorong sinkron stok ke marketplace.');
        }

        $skuQuery = trim($skuQuery);
        if ($skuQuery === '') {
            throw new InvalidArgumentException('Sebutkan kode SKU atau nama produk yang stoknya ingin didorong ke marketplace.');
        }

        $sku = $this->findMasterSku($skuQuery);
        if ($sku === null) {
            throw new InvalidArgumentException("SKU atau produk \"{$skuQuery}\" tidak ditemukan di daftar stok aktif.");
        }

        $sku->load(['listings.channel']);
        $channels = $sku->listings
            ->filter(fn ($l): bool => (bool) $l->sync_stock && $l->channel !== null && (bool) $l->channel->is_active)
            ->map(fn ($l): string => (string) $l->channel->name)
            ->unique()
            ->values()
            ->all();

        $available = max(0, $sku->effectiveStock() - (int) $sku->safety_buffer);

        return AssistantAction::query()->create([
            'user_id' => $user->id,
            'type' => 'push_marketplace_stock',
            'payload' => [
                'master_sku_id' => $sku->id,
                'sku' => $sku->sku,
                'name' => $sku->name,
                'stock_on_hand' => (int) $sku->stock_on_hand,
                'available_stock' => $available,
                'channels' => $channels,
            ],
        ]);
    }

    /**
     * Usulan simpan Target & Standar Bisnis JUNSO (khusus Owner, butuh ACC).
     *
     * @param  array<string, mixed>  $targets
     */
    public function proposeBusinessTargets(User $user, array $targets): AssistantAction
    {
        $this->requireOwner($user, 'Hanya Owner yang dapat mengubah Target dan Standar Bisnis JUNSO.');

        $current = app(AssistantIntelligenceService::class)->businessTargets();
        $next = [
            'monthly_revenue' => array_key_exists('monthly_revenue', $targets) && $targets['monthly_revenue'] !== null
                ? max(0, (int) $targets['monthly_revenue'])
                : $current['monthly_revenue'],
            'min_margin_pct' => array_key_exists('min_margin_pct', $targets) && $targets['min_margin_pct'] !== null
                ? round(max(1.0, min(90.0, (float) $targets['min_margin_pct'])), 1)
                : $current['min_margin_pct'],
            'safety_stock_days' => array_key_exists('safety_stock_days', $targets) && $targets['safety_stock_days'] !== null
                ? max(3, min(180, (int) $targets['safety_stock_days']))
                : $current['safety_stock_days'],
            'max_ad_ratio_pct' => array_key_exists('max_ad_ratio_pct', $targets) && $targets['max_ad_ratio_pct'] !== null
                ? round(max(1.0, min(80.0, (float) $targets['max_ad_ratio_pct'])), 1)
                : $current['max_ad_ratio_pct'],
        ];

        return AssistantAction::query()->create([
            'user_id' => $user->id,
            'type' => 'save_business_targets',
            'payload' => $next,
        ]);
    }

    // ---------------------------------------------------------------------
    // Tampilan usulan di chat
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function present(AssistantAction $a): array
    {
        $p = $a->payload;
        $status = $this->effectiveStatus($a);

        [$title, $fields, $approveLabel] = match ($a->type) {
            'send_note' => [
                'Kirim NOT ke '.collect($p['recipients'])->pluck('name')->implode(', '),
                array_values(array_filter([
                    ['label' => 'Judul', 'value' => $p['title']],
                    $p['description'] !== '' ? ['label' => 'Isi', 'value' => $p['description']] : null,
                    ['label' => 'Tanggal', 'value' => Carbon::parse($p['task_date'])->locale('id')->translatedFormat('j M Y').($p['due_time'] ? ', jam '.$p['due_time'] : '')],
                    ['label' => 'Prioritas', 'value' => TaskPriority::from($p['priority'])->label()],
                ])),
                'ACC dan kirim',
            ],
            'review_task' => [
                ($p['decision'] === 'completed' ? 'ACC tugas selesai: ' : 'Minta revisi: ').$p['task_title'],
                array_values(array_filter([
                    ['label' => 'Karyawan', 'value' => $p['assignee'] ?? 'Semua karyawan'],
                    ['label' => 'Status sekarang', 'value' => TaskStatus::tryFrom($p['current_status'])?->label() ?? $p['current_status']],
                    ['label' => 'Diubah menjadi', 'value' => $p['decision'] === 'completed' ? TaskStatus::Completed->label() : TaskStatus::Revision->label()],
                    $p['note'] !== '' ? ['label' => 'Catatan', 'value' => $p['note']] : null,
                ])),
                $p['decision'] === 'completed' ? 'ACC selesai' : 'ACC revisi',
            ],
            'request_access' => [
                'Minta akses ke Administrator',
                array_values(array_filter([
                    ['label' => 'Izin', 'value' => $p['permission_label']],
                    $p['reason'] !== '' ? ['label' => 'Alasan', 'value' => $p['reason']] : null,
                ])),
                'ACC dan kirim permintaan',
            ],
            'report_admin' => [
                'Laporkan masalah ke Administrator',
                [['label' => 'Pesan', 'value' => $p['message']]],
                'ACC dan kirim ke Admin',
            ],
            'create_restock_po' => [
                'Buat Draft Purchase Order Restock ('.count($p['items'] ?? []).' SKU)',
                array_values(array_filter([
                    ['label' => 'Supplier', 'value' => (string) ($p['supplier_name'] ?? 'Supplier Utama JUNSO')],
                    ['label' => 'Item SKU', 'value' => collect($p['items'] ?? [])->map(fn (array $it): string => "{$it['sku']} ({$it['qty_ordered']} pcs)")->implode(', ')],
                    ['label' => 'Estimasi Tiba', 'value' => ! empty($p['expected_date']) ? Carbon::parse($p['expected_date'])->locale('id')->translatedFormat('j M Y') : '-'],
                    ($p['show_cost'] ?? false) && (int) ($p['total_cost'] ?? 0) > 0
                        ? ['label' => 'Estimasi Total HPP', 'value' => 'Rp '.number_format((int) $p['total_cost'], 0, ',', '.')]
                        : null,
                    ! empty($p['note']) ? ['label' => 'Catatan', 'value' => (string) $p['note']] : null,
                ])),
                'ACC dan buat PO',
            ],
            'push_marketplace_stock' => [
                'Dorong Stok '.($p['sku'] ?? 'SKU').' ke Marketplace',
                [
                    ['label' => 'Produk', 'value' => ($p['name'] ?? '').' ('.($p['sku'] ?? '').')'],
                    ['label' => 'Stok Didorong', 'value' => (string) ($p['available_stock'] ?? 0).' pcs (gudang: '.($p['stock_on_hand'] ?? 0).' pcs)'],
                    ['label' => 'Kanal Tertaut', 'value' => ! empty($p['channels']) ? implode(', ', $p['channels']) : 'Semua kanal aktif bertautan'],
                ],
                'ACC dan dorong stok',
            ],
            'save_business_targets' => [
                'Simpan Target dan Standar Bisnis JUNSO',
                [
                    ['label' => 'Target Omzet Bulanan', 'value' => (int) ($p['monthly_revenue'] ?? 0) > 0 ? 'Rp '.number_format((int) $p['monthly_revenue'], 0, ',', '.') : 'Belum ditetapkan'],
                    ['label' => 'Margin Bersih Minimal', 'value' => ($p['min_margin_pct'] ?? 25).'%'],
                    ['label' => 'Batas Aman Stok', 'value' => ($p['safety_stock_days'] ?? 14).' hari'],
                    ['label' => 'Batas Maks Rasio Iklan', 'value' => ($p['max_ad_ratio_pct'] ?? 20).'%'],
                ],
                'ACC dan simpan standar',
            ],
            default => in_array($a->type, AssistantStoreToolkit::ACTION_TYPES, true)
                ? app(AssistantStoreToolkit::class)->present($a->type, $p)
                : ['Aksi', [], 'ACC'],
        };

        return [
            'type' => 'action',
            'id' => $a->id,
            'kind' => $a->type,
            'title' => $title,
            'fields' => $fields,
            'files' => $p['files'] ?? [],
            'approve_label' => $approveLabel,
            'status' => $status,
            'result' => $a->result,
        ];
    }

    private function effectiveStatus(AssistantAction $a): string
    {
        if ($a->status === 'pending' && $a->created_at?->lt(now()->subHours(self::EXPIRES_HOURS))) {
            return 'expired';
        }

        return $a->status;
    }

    // ---------------------------------------------------------------------
    // ACC / batal
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed> blok aksi terbaru
     */
    public function approve(User $user, AssistantAction $a): array
    {
        $this->assertOwnPending($user, $a);

        try {
            $result = DB::transaction(fn (): array => match ($a->type) {
                'send_note' => $this->runSendNote($user, $a->payload),
                'review_task' => $this->runReview($user, $a->payload),
                'report_admin' => $this->runReport($user, $a->payload),
                'request_access' => $this->runAccess($user, $a->payload),
                'create_restock_po' => $this->runCreateRestockPo($user, $a->payload),
                'push_marketplace_stock' => $this->runPushMarketplaceStock($user, $a->payload),
                'save_business_targets' => $this->runSaveBusinessTargets($user, $a->payload),
                'web_accept_payment', 'wa_group_reply', 'wa_group_announcement' => app(AssistantStoreToolkit::class)->run($user, $a->type, $a->payload),
                default => throw new RuntimeException('Jenis aksi tidak dikenal.'),
            });
            $a->update(['status' => 'approved', 'result' => $result, 'executed_at' => now()]);
        } catch (InvalidArgumentException $e) {
            $a->update(['status' => 'failed', 'result' => ['message' => $e->getMessage()]]);
        }

        return $this->present($a->refresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(User $user, AssistantAction $a): array
    {
        $this->assertOwnPending($user, $a);
        $a->update(['status' => 'cancelled', 'result' => ['message' => 'Dibatalkan.']]);

        return $this->present($a->refresh());
    }

    private function assertOwnPending(User $user, AssistantAction $a): void
    {
        abort_if($a->user_id !== $user->id, 403, 'Usulan ini bukan milik Anda.');
        abort_if($this->effectiveStatus($a) !== 'pending', 409, 'Usulan ini sudah diproses atau kedaluwarsa.');
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: string}
     */
    private function runSendNote(User $owner, array $p): array
    {
        $this->requireOwner($owner, 'Hanya Owner yang bisa mengirim NOT.');

        $recipients = User::query()
            ->whereIn('id', collect($p['recipients'])->pluck('id'))
            ->where('role', UserRole::Karyawan->value)
            ->where('is_active', true)
            ->get();
        if ($recipients->isEmpty()) {
            throw new InvalidArgumentException('Karyawan penerima sudah tidak aktif.');
        }

        $files = $this->files->owned($owner, collect($p['files'] ?? [])->pluck('id')->all());

        foreach ($recipients as $r) {
            $task = DailyTask::query()->create([
                'created_by' => $owner->id,
                'assigned_to' => $r->id,
                'title' => $p['title'],
                'description' => $p['description'] !== '' ? $p['description'] : null,
                'category' => 'operasional',
                'priority' => $p['priority'],
                'status' => TaskStatus::Pending,
                'task_date' => $p['task_date'],
                'due_time' => $p['due_time'],
                'is_pinned_note' => false,
                'source_label' => 'Dari Asisten',
            ]);

            $lastId = null;
            foreach ($files as $f) {
                $lastId = DailyTaskMessage::query()->create([
                    'daily_task_id' => $task->id,
                    'user_id' => $owner->id,
                    'message' => "Lampiran: {$f->name}",
                    'message_type' => 'reply',
                    ...$this->files->copyToTask($f, $task->id),
                ])->id;
            }
            if ($lastId !== null) {
                DailyTaskRead::query()->updateOrCreate(
                    ['daily_task_id' => $task->id, 'user_id' => $owner->id],
                    ['last_read_message_id' => $lastId],
                );
            }
        }

        return [
            'message' => 'NOT terkirim ke '.$recipients->pluck('name')->implode(', ').'.',
            'link' => '/tasks',
        ];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: string}
     */
    private function runReview(User $owner, array $p): array
    {
        $this->requireOwner($owner, 'Hanya Owner yang bisa meng-ACC tugas.');

        $task = DailyTask::query()->visibleTo($owner)->find($p['task_id']);
        if ($task === null) {
            throw new InvalidArgumentException('Tugas sudah dihapus.');
        }

        $next = $p['decision'] === 'completed' ? TaskStatus::Completed : TaskStatus::Revision;
        $task->update(['status' => $next, ...($next === TaskStatus::Completed ? ['completed_at' => now()] : [])]);

        if (($p['note'] ?? '') !== '') {
            DailyTaskMessage::query()->create([
                'daily_task_id' => $task->id,
                'user_id' => $owner->id,
                'message' => $p['note'],
                'message_type' => 'status_update',
            ]);
        }

        return [
            'message' => "Tugas \"{$task->title}\" diubah menjadi {$next->label()}.",
            'link' => '/tasks',
        ];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: null}
     */
    private function runReport(User $user, array $p): array
    {
        AssistantReport::query()->create([
            'user_id' => $user->id,
            'message' => $p['message'],
            'transcript' => $p['transcript'] ?? [],
            'page' => $p['page'] ?? null,
        ]);

        return ['message' => 'Laporan terkirim ke Administrator. Balasannya akan muncul di chat ini.', 'link' => null];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: null}
     */
    private function runAccess(User $user, array $p): array
    {
        $this->access->submit($user, Permission::from($p['permission']), $p['reason'] ?? null);

        return ['message' => 'Permintaan akses terkirim ke Administrator. Anda akan mendapat notifikasi saat diputuskan.', 'link' => null];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: string}
     */
    private function runCreateRestockPo(User $user, array $p): array
    {
        $this->requireWarehouseManager($user, 'Hanya Owner atau staf dengan izin Gudang (PO dan Stok Opname) yang bisa membuat Purchase Order.');

        $rawItems = is_array($p['items'] ?? null) ? $p['items'] : [];
        if ($rawItems === []) {
            throw new InvalidArgumentException('Daftar item PO kosong.');
        }

        $poNumber = 'PO-AI-'.now('Asia/Jakarta')->format('YmdHis').'-'.random_int(10, 99);
        $po = PurchaseOrder::query()->create([
            'po_number' => $poNumber,
            'supplier_name' => (string) ($p['supplier_name'] ?? 'Supplier Utama JUNSO'),
            'status' => 'ordered',
            'expected_date' => $p['expected_date'] ?? null,
            'total_cost' => 0,
            'note' => $p['note'] ?? null,
            'created_by' => $user->id,
        ]);

        $totalCost = 0;
        $skuCount = 0;
        foreach ($rawItems as $row) {
            $sku = MasterSku::query()->find((int) ($row['master_sku_id'] ?? 0));
            if ($sku === null) {
                continue;
            }
            $qty = max(1, (int) ($row['qty_ordered'] ?? 1));
            $unitCost = isset($row['unit_cost']) ? max(0, (int) $row['unit_cost']) : (int) $sku->cost_price;

            PurchaseOrderItem::query()->create([
                'purchase_order_id' => $po->id,
                'master_sku_id' => $sku->id,
                'qty_ordered' => $qty,
                'qty_received' => 0,
                'unit_cost' => $unitCost,
            ]);
            $totalCost += ($qty * $unitCost);
            $skuCount++;
        }

        if ($skuCount === 0) {
            throw new InvalidArgumentException('SKU pada draft PO sudah tidak ditemukan di database.');
        }

        $po->update(['total_cost' => $totalCost]);

        return [
            'message' => "Purchase Order {$po->po_number} untuk {$skuCount} SKU berhasil dibuat di Gudang ERP.",
            'link' => '/warehouse',
        ];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: string}
     */
    private function runPushMarketplaceStock(User $user, array $p): array
    {
        if (
            $user->userRole() !== UserRole::Owner
            && $user->userRole() !== UserRole::Administrator
            && ! $user->hasPermission(Permission::StockManage)
        ) {
            throw new InvalidArgumentException('Anda tidak memiliki izin mendorong sinkron stok.');
        }

        $sku = MasterSku::query()->find((int) ($p['master_sku_id'] ?? 0));
        if ($sku === null) {
            throw new InvalidArgumentException('SKU sudah dihapus atau tidak ditemukan.');
        }

        $res = app(InventoryService::class)->pushSkuAndParentBundles($sku);
        $pushed = (int) ($res['pushed'] ?? 0);
        $failed = (int) ($res['failed'] ?? 0);

        $msg = $pushed === 0 && $failed === 0
            ? "Tidak ada listing kanal aktif yang bertautan untuk {$sku->sku}. Tautkan listing dulu di halaman Stok."
            : ($failed === 0
                ? "Stok {$sku->sku} berhasil didorong ke {$pushed} listing kanal aktif."
                : "Stok {$sku->sku} selesai didorong: {$pushed} berhasil, {$failed} gagal (cek Log Sinkron).");

        return [
            'message' => $msg,
            'link' => '/inventory',
        ];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{message: string, link: string}
     */
    private function runSaveBusinessTargets(User $user, array $p): array
    {
        $this->requireOwner($user, 'Hanya Owner yang dapat menyimpan Target dan Standar Bisnis JUNSO.');

        $saved = app(AssistantIntelligenceService::class)->saveBusinessTargets($p);
        $revText = $saved['monthly_revenue'] > 0
            ? 'Rp '.number_format($saved['monthly_revenue'], 0, ',', '.')
            : 'belum ditetapkan';

        return [
            'message' => "Standar Bisnis JUNSO disimpan (Target Omzet: {$revText}, Margin >= {$saved['min_margin_pct']}%, Safety Stock: {$saved['safety_stock_days']} hari, Maks Iklan: {$saved['max_ad_ratio_pct']}%).",
            'link' => '/finance',
        ];
    }

    private function requireWarehouseManager(User $user, string $message): void
    {
        if ($user->userRole() !== UserRole::Owner && ! $user->hasPermission(Permission::WarehouseManage)) {
            throw new InvalidArgumentException($message);
        }
    }

    private function findMasterSku(string $query): ?MasterSku
    {
        $qLower = Str::lower(trim($query));
        if ($qLower === '') {
            return null;
        }

        return MasterSku::query()
            ->where('is_active', true)
            ->where(function ($q) use ($qLower): void {
                $q->whereRaw('LOWER(sku) = ?', [$qLower])
                    ->orWhereRaw('LOWER(sku) LIKE ?', ['%'.$qLower.'%'])
                    ->orWhereRaw('LOWER(name) LIKE ?', ['%'.$qLower.'%']);
            })
            ->orderByDesc('is_sellable')
            ->first();
    }

    private function requireOwner(User $user, string $message): void
    {
        if ($user->userRole() !== UserRole::Owner) {
            throw new InvalidArgumentException($message);
        }
    }

    private function validDate(?string $date): ?string
    {
        if ($date === null || trim($date) === '') {
            return null;
        }
        try {
            return Carbon::parse($date, 'Asia/Jakarta')->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
