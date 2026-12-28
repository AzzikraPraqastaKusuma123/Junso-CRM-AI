<?php

namespace App\Services\Assistant;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Daftar data yang boleh dibaca asisten, per peran.
 *
 * Semua tabel bisnis & sistem terdaftar di sini agar asisten bisa menjawab apa pun
 * tentang isi database, tetapi hanya lewat kolom yang diizinkan:
 *  - Kolom uang ("money") hanya untuk Owner.
 *  - Kolom data pribadi ("pii": telepon/email/WA) hanya untuk Owner.
 *  - Kredensial, token, password, payload mentah, dan pengaturan tidak
 *    pernah terdaftar sehingga tidak mungkin terbaca.
 *  - Administrator hanya melihat tabel sistem (koneksi, sinkron, alert, audit, token AI).
 *
 * Pembacaan selalu lewat query builder (tanpa SQL mentah dari model AI),
 * mendukung relasi JOIN resmi (hemat ronde & hemat token), dibatasi maks 100 baris.
 */
class DataCatalog
{
    public const MAX_ROWS = 100;

    private const DEFAULT_LIMIT = 25;

    /**
     * roles: peran yang boleh membaca tabel.
     * cols: kolom yang boleh dibaca semua peran tersebut.
     * money / pii: kolom tambahan khusus Owner.
     * admin_only_cols: kolom tambahan khusus Administrator.
     * owner_only_cols: kolom tambahan untuk Owner & Administrator.
     * scope: pembatasan baris untuk Karyawan.
     *
     * @var array<string, array{label: string, roles: list<string>, cols: list<string>, money?: list<string>, pii?: list<string>, owner_only_cols?: list<string>, admin_only_cols?: list<string>, scope?: string}>
     */
    private const TABLES = [
        'master_skus' => [
            'label' => 'Produk / SKU gudang (stok, status jual, bundle)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'sku', 'accurate_code', 'barcode', 'name', 'product_name', 'variant_name', 'category_name', 'item_type', 'unit', 'weight_grams', 'stock_on_hand', 'safety_buffer', 'is_bundle', 'is_sellable', 'is_active', 'created_at', 'updated_at'],
            'money' => ['price', 'cost_price', 'packaging_cost'],
        ],
        'sku_bundle_items' => [
            'label' => 'Isi paket/bundle (bundle_sku_id berisi component_sku_id sebanyak qty)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'bundle_sku_id', 'component_sku_id', 'qty'],
        ],
        'omnichannel_orders' => [
            'label' => 'Pesanan semua toko (status_unified: unpaid, ready_to_ship, processing, shipped, completed, cancelled. Lunas = ready_to_ship, processing, shipped, completed; fee_source: tiktok_settled, shopee_escrow, pending)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'channel_id', 'crm_customer_id', 'external_order_id', 'order_number', 'status_unified', 'status_raw', 'fee_source', 'fee_synced_at', 'is_sample', 'voucher_code', 'shipping_provider', 'shipping_service', 'airwaybill_number', 'buyer_name', 'shipping_city', 'ordered_at', 'shipped_at', 'completed_at', 'cancelled_at'],
            'money' => ['subtotal', 'discount_amount', 'platform_fee', 'shipping_cost', 'gross_amount', 'net_payout'],
            'pii' => ['buyer_phone'],
        ],
        'omnichannel_order_items' => [
            'label' => 'Barang di dalam pesanan (qty per produk)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'omnichannel_order_id', 'master_sku_id', 'sku', 'product_name', 'variant_name', 'qty'],
            'money' => ['unit_price', 'line_total'],
        ],
        'channels' => [
            'label' => 'Toko/kanal penjualan (web_junso, shopee, tiktok, offline_event)',
            'roles' => ['owner', 'karyawan', 'administrator'],
            'cols' => ['id', 'code', 'name', 'shop_name', 'mode', 'is_active', 'last_synced_at', 'token_expires_at'],
        ],
        'channel_listings' => [
            'label' => 'Produk yang tayang di tiap toko (stok terakhir dikirim)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'channel_id', 'master_sku_id', 'external_product_id', 'external_sku', 'external_name', 'sync_stock', 'last_synced_stock', 'last_synced_at'],
            'money' => ['channel_price'],
        ],
        'crm_customers' => [
            'label' => 'Pelanggan dan member Skin Club (segmen RFM, jumlah order, tipe kulit)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'name', 'city', 'province', 'skin_type', 'goals', 'interest', 'member_no', 'membership_status', 'points_balance', 'orders_count', 'last_order_at', 'rfm_segment', 'ai_notes', 'created_at'],
            'money' => ['total_spent'],
            'pii' => ['phone_normalized', 'email'],
        ],
        'inventory_movements' => [
            'label' => 'Riwayat keluar-masuk stok (delta + saldo setelahnya)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'master_sku_id', 'delta', 'stock_after', 'source', 'reference_id', 'note', 'created_at'],
        ],
        'stock_batches' => [
            'label' => 'Batch stok dan tanggal kedaluwarsa',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'master_sku_id', 'purchase_order_id', 'batch_code', 'expired_at', 'qty_initial', 'qty_remaining', 'received_at'],
        ],
        'stock_opnames' => [
            'label' => 'Stok opname (hitung fisik)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'opname_number', 'status', 'note', 'created_by', 'submitted_by', 'approved_by', 'submitted_at', 'approved_at', 'created_at'],
        ],
        'stock_opname_items' => [
            'label' => 'Detail stok opname (stok sistem vs fisik)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'stock_opname_id', 'master_sku_id', 'system_qty', 'physical_qty', 'variance', 'reason'],
        ],
        'purchase_orders' => [
            'label' => 'Pesanan ke maklon/supplier (PO)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'po_number', 'supplier_name', 'status', 'expected_date', 'received_at', 'note', 'created_by', 'received_by', 'created_at'],
            'money' => ['total_cost'],
        ],
        'purchase_order_items' => [
            'label' => 'Barang di dalam PO maklon',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'purchase_order_id', 'master_sku_id', 'qty_ordered', 'qty_received', 'batch_code', 'expired_at'],
            'money' => ['unit_cost'],
        ],
        'live_sessions' => [
            'label' => 'Sesi LIVE TikTok dan Shopee (views_total, peak_viewers, likes, comments, orders, host, account_type: official/affiliate)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'created_by', 'platform', 'host_name', 'title', 'started_at', 'ended_at', 'is_live', 'views_total', 'unique_viewers', 'viewers_total', 'peak_viewers', 'current_viewers', 'avg_watch_seconds', 'new_followers', 'likes_count', 'comments_count', 'shares_count', 'product_clicks', 'product_impressions', 'products_pinned', 'ctr_pct', 'click_to_order_pct', 'orders_count', 'buyers_count', 'units_sold', 'notes', 'source', 'account_type'],
            'money' => ['gmv', 'avg_price', 'ad_spend'],
        ],
        'live_session_snapshots' => [
            'label' => 'Potret penonton dan pesanan LIVE per menit (story LIVE)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'live_session_id', 'captured_at', 'current_viewers', 'views_total', 'likes_count', 'orders_count', 'units_sold', 'source'],
            'money' => ['gmv'],
        ],
        'live_session_products' => [
            'label' => 'Produk terjual per sesi Live',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'live_session_id', 'master_sku_id', 'units_sold'],
        ],
        'content_posts' => [
            'label' => 'Konten video TikTok Organik (from_tiktok_content=1), TikTok Shop, dan Shopee Video (views, likes, comments, shares, orders, account_type)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'created_by', 'platform', 'title', 'url', 'pillar', 'posted_at', 'duration_seconds', 'views', 'likes', 'comments', 'shares', 'product_clicks', 'ctr_pct', 'orders_count', 'units_sold', 'avg_customers', 'notes', 'source', 'account_type', 'from_tiktok_content'],
            'money' => ['gmv', 'gpm', 'ad_spend'],
        ],
        'content_daily_stats' => [
            'label' => 'Pertumbuhan views/likes/order konten harian',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'content_post_id', 'stat_date', 'views', 'likes', 'comments', 'shares', 'orders_count'],
        ],
        'content_post_products' => [
            'label' => 'Produk terjual per konten',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'content_post_id', 'master_sku_id', 'units_sold'],
        ],
        'affiliate_submissions' => [
            'label' => 'Daftar kreator affiliate Junso (handle TikTok/Shopee, followers terverifikasi, avg views, status aktif)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'full_name', 'tiktok_username', 'tiktok_verify_status', 'tiktok_nickname', 'tiktok_creator_level', 'tiktok_followers', 'tiktok_avg_video_views', 'tiktok_avg_live_views', 'tiktok_verified_at', 'shopee_username', 'status', 'submitted_at'],
            'money' => ['tiktok_creator_gmv'],
            'pii' => ['whatsapp', 'whatsapp_normalized'],
        ],
        'tiktok_affiliate_orders' => [
            'label' => 'Pesanan dan komisi affiliate TikTok Shop per kreator',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'channel_id', 'affiliate_submission_id', 'master_sku_id', 'external_order_id', 'creator_username', 'product_name', 'seller_sku', 'content_type', 'collaboration_type', 'order_status', 'quantity', 'commission_rate_bps', 'ordered_at'],
            'money' => ['gross_amount', 'estimated_commission', 'actual_commission'],
        ],
        'affiliate_tracking_links' => [
            'label' => 'Tracking link affiliate (total klik, klik unik, kreator, produk)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'code', 'affiliate_submission_id', 'master_sku_id', 'creator_username', 'title', 'channel', 'tiktok_link_status', 'clicks_total', 'unique_clicks', 'last_clicked_at', 'is_active', 'created_at'],
        ],
        'affiliate_link_clicks' => [
            'label' => 'Log klik tracking link affiliate (perangkat dan waktu)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'affiliate_tracking_link_id', 'device_type', 'clicked_at'],
        ],
        'daily_tasks' => [
            'label' => 'NOT / tugas harian (status, prioritas, tenggat)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'created_by', 'assigned_to', 'title', 'description', 'category', 'priority', 'status', 'task_date', 'due_time', 'is_pinned_note', 'submitted_at', 'completed_at', 'created_at'],
            'scope' => 'own_tasks',
        ],
        'erp_expenses' => [
            'label' => 'Biaya operasional dan iklan',
            'roles' => ['owner'],
            'cols' => ['id', 'expense_date', 'category', 'channel_id', 'title', 'amount', 'note', 'created_by'],
        ],
        'system_alerts' => [
            'label' => 'Alert gangguan API, token, webhook, dan retur (status: open/resolved)',
            'roles' => ['owner', 'administrator'],
            'cols' => ['id', 'channel_id', 'code', 'severity', 'title', 'message', 'status', 'occurrences', 'first_occurred_at', 'last_occurred_at', 'resolved_at'],
            'admin_only_cols' => ['action_hint', 'action_url', 'resolution_note'],
        ],
        'sync_logs' => [
            'label' => 'Log sinkronisasi toko (berhasil/gagal)',
            'roles' => ['owner', 'karyawan', 'administrator'],
            'cols' => ['id', 'channel_id', 'direction', 'topic', 'external_id', 'status', 'message', 'created_at'],
        ],
        'ai_token_usages' => [
            'label' => 'Log pemakaian token AI riil (provider, model, fitur, prompt/output/thought/total token)',
            'roles' => ['administrator'],
            'cols' => ['id', 'user_id', 'provider', 'model', 'feature', 'status', 'prompt_tokens', 'output_tokens', 'thought_tokens', 'total_tokens', 'duration_ms', 'http_status', 'error_message', 'created_at'],
        ],
        'users' => [
            'label' => 'Akun tim (nama, peran, status aktif, login terakhir)',
            'roles' => ['owner', 'karyawan', 'administrator'],
            'cols' => ['id', 'name', 'role', 'is_active'],
            'owner_only_cols' => ['email', 'last_login_at', 'created_at'],
        ],
        'login_audit_logs' => [
            'label' => 'Riwayat login (berhasil/gagal, IP)',
            'roles' => ['owner', 'administrator'],
            'cols' => ['id', 'user_id', 'email', 'role', 'event', 'ip_address', 'note', 'created_at'],
        ],
        'attendance_records' => [
            'label' => 'Absensi harian karyawan, jam WIB dari server (status: on_time tepat waktu, late terlambat, excused izin, sick sakit, leave cuti, field dinas luar, absent alpha; review_status: approved, pending, rejected; check_in_zone: in, gray, out)',
            'roles' => ['owner', 'administrator'],
            'cols' => ['id', 'user_id', 'attendance_date', 'mode', 'status', 'check_in_at', 'check_out_at', 'late_minutes', 'work_minutes', 'early_leave_minutes', 'overtime_minutes', 'check_in_distance_m', 'check_in_zone', 'check_in_office_network', 'ai_status', 'ai_score', 'review_status', 'is_manual'],
        ],
        'attendance_requests' => [
            'label' => 'Pengajuan izin, sakit, cuti, dan dinas luar (type: excused, sick, leave, field; status: pending, approved, rejected)',
            'roles' => ['owner', 'administrator'],
            'cols' => ['id', 'user_id', 'type', 'start_date', 'end_date', 'reason', 'status', 'decided_at', 'created_at'],
        ],
    ];

    /**
     * Daftar relasi JOIN aman yang diizinkan untuk `baca_data` (menghemat ronde & token).
     *
     * @var array<string, array<string, array{local: string, foreign: string, label_col: string, alias: string}>>
     */
    private const RELATIONS = [
        'omnichannel_orders' => [
            'channels' => ['local' => 'channel_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'channel_name'],
            'crm_customers' => ['local' => 'crm_customer_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'customer_name'],
        ],
        'omnichannel_order_items' => [
            'master_skus' => ['local' => 'master_sku_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'sku_name'],
            'omnichannel_orders' => ['local' => 'omnichannel_order_id', 'foreign' => 'id', 'label_col' => 'status_unified', 'alias' => 'order_status'],
        ],
        'channel_listings' => [
            'channels' => ['local' => 'channel_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'channel_name'],
            'master_skus' => ['local' => 'master_sku_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'sku_name'],
        ],
        'tiktok_affiliate_orders' => [
            'affiliate_submissions' => ['local' => 'affiliate_submission_id', 'foreign' => 'id', 'label_col' => 'full_name', 'alias' => 'creator_full_name'],
            'master_skus' => ['local' => 'master_sku_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'sku_name'],
        ],
        'affiliate_tracking_links' => [
            'affiliate_submissions' => ['local' => 'affiliate_submission_id', 'foreign' => 'id', 'label_col' => 'full_name', 'alias' => 'creator_full_name'],
            'master_skus' => ['local' => 'master_sku_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'sku_name'],
        ],
        'live_session_products' => [
            'master_skus' => ['local' => 'master_sku_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'sku_name'],
            'live_sessions' => ['local' => 'live_session_id', 'foreign' => 'id', 'label_col' => 'title', 'alias' => 'live_title'],
        ],
        'content_post_products' => [
            'master_skus' => ['local' => 'master_sku_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'sku_name'],
            'content_posts' => ['local' => 'content_post_id', 'foreign' => 'id', 'label_col' => 'title', 'alias' => 'content_title'],
        ],
        'inventory_movements' => [
            'master_skus' => ['local' => 'master_sku_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'sku_name'],
        ],
        'sync_logs' => [
            'channels' => ['local' => 'channel_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'channel_name'],
        ],
        'system_alerts' => [
            'channels' => ['local' => 'channel_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'channel_name'],
        ],
        'attendance_records' => [
            'users' => ['local' => 'user_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'employee_name'],
        ],
        'attendance_requests' => [
            'users' => ['local' => 'user_id', 'foreign' => 'id', 'label_col' => 'name', 'alias' => 'employee_name'],
        ],
    ];

    private const OPS = ['=', '!=', '>', '>=', '<', '<=', 'like', 'in', 'null', 'not_null'];

    private const AGG = ['count', 'sum', 'avg', 'min', 'max'];

    /**
     * Kolom yang boleh dibaca peran ini pada sebuah tabel.
     *
     * @return list<string>
     */
    public function columns(string $table, UserRole $role): array
    {
        $def = self::TABLES[$table] ?? null;
        if ($def === null || ! in_array($role->value, $def['roles'], true)) {
            return [];
        }

        $cols = $def['cols'];
        if ($role === UserRole::Owner || $role === UserRole::Administrator) {
            $cols = [...$cols, ...($def['owner_only_cols'] ?? [])];
        }
        if ($role === UserRole::Administrator) {
            $cols = [...$cols, ...($def['admin_only_cols'] ?? [])];
        }
        if ($role === UserRole::Owner) {
            $cols = [...$cols, ...($def['money'] ?? []), ...($def['pii'] ?? [])];
        }

        return array_values(array_unique($cols));
    }

    /**
     * Ringkasan katalog untuk peran ini: tabel, keterangan, jumlah baris, kolom.
     *
     * @return list<array{table: string, label: string, rows: int, columns: list<string>, joins: list<string>}>
     */
    public function describe(User $user): array
    {
        $role = $user->userRole();
        $out = [];

        foreach (self::TABLES as $table => $def) {
            $cols = $this->columns($table, $role);
            if ($cols === [] || ! Schema::hasTable($table)) {
                continue;
            }

            $joins = [];
            foreach (self::RELATIONS[$table] ?? [] as $target => $_rel) {
                if ($this->columns($target, $role) !== []) {
                    $joins[] = $target;
                }
            }

            $out[] = [
                'table' => $table,
                'label' => $def['label'],
                'rows' => (int) $this->scoped($table, $user)->count(),
                'columns' => array_values(array_filter($cols, fn (string $c): bool => Schema::hasColumn($table, $c))),
                'joins' => $joins,
            ];
        }

        return $out;
    }

    /**
     * Daftar tabel super-padat (1 baris per tabel) untuk disisipkan di system prompt agar hemat token.
     */
    public function compactTableList(User $user): string
    {
        $role = $user->userRole();
        $lines = [];
        foreach (self::TABLES as $table => $def) {
            if ($this->columns($table, $role) === []) {
                continue;
            }
            $lines[] = "- {$table}: {$def['label']}";
        }

        return implode("\n", $lines);
    }

    /**
     * Baca data sesuai spesifikasi (dari model AI). Semua nama tabel & kolom
     * divalidasi terhadap daftar izin; nilai filter selalu di-bind.
     *
     * @param  array<string, mixed>  $spec
     * @return array{table: string, rows: list<array<string, mixed>>, row_count: int, truncated: bool}
     */
    public function query(User $user, array $spec): array
    {
        $role = $user->userRole();
        $table = (string) ($spec['table'] ?? '');
        $allowed = $this->columns($table, $role);

        if ($allowed === []) {
            throw new InvalidArgumentException("Tabel '{$table}' tidak tersedia untuk peran Anda. Panggil daftar_data untuk melihat tabel yang boleh dibaca.");
        }

        $check = function (string $col) use ($allowed, $table): string {
            if (! in_array($col, $allowed, true)) {
                throw new InvalidArgumentException("Kolom '{$col}' tidak boleh dibaca pada tabel {$table}.");
            }

            return $col;
        };

        $q = $this->scoped($table, $user);

        // Relasi JOIN aman (opsional) — menggabungkan nama relasi tanpa perlu ronde query tambahan.
        $joinTarget = isset($spec['join']) ? trim((string) $spec['join']) : '';
        $joinMeta = null;
        if ($joinTarget !== '') {
            $rel = self::RELATIONS[$table][$joinTarget] ?? null;
            if ($rel === null || $this->columns($joinTarget, $role) === []) {
                throw new InvalidArgumentException("Relasi join '{$joinTarget}' tidak tersedia untuk tabel {$table}.");
            }
            $q->leftJoin($joinTarget, "{$table}.{$rel['local']}", '=', "{$joinTarget}.{$rel['foreign']}");
            $joinMeta = ['table' => $joinTarget, ...$rel];
        }

        $qualify = fn (string $col): string => $joinMeta !== null ? "{$table}.{$col}" : $col;

        foreach ((array) ($spec['filters'] ?? []) as $f) {
            if (! is_array($f)) {
                continue;
            }
            $col = $qualify($check((string) ($f['column'] ?? '')));
            $op = strtolower((string) ($f['op'] ?? '='));
            $val = $f['value'] ?? null;
            if (is_string($val) && in_array(strtolower($val), ['true', 'false'], true)) {
                $val = strtolower($val) === 'true' ? 1 : 0;
            }

            if (! in_array($op, self::OPS, true)) {
                throw new InvalidArgumentException("Operator '{$op}' tidak dikenal.");
            }

            match ($op) {
                'null' => $q->whereNull($col),
                'not_null' => $q->whereNotNull($col),
                'in' => $q->whereIn($col, is_array($val) ? $val : array_map('trim', explode(',', (string) $val))),
                'like' => $q->where($col, 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $val).'%'),
                default => $q->where($col, $op, $val),
            };
        }

        $select = [];
        $groupBy = [];

        $dateGroup = is_array($spec['group_by_date'] ?? null) ? $spec['group_by_date'] : null;
        if ($dateGroup !== null) {
            $col = $qualify($check((string) ($dateGroup['column'] ?? '')));
            $unit = ($dateGroup['unit'] ?? 'day') === 'month' ? 'month' : 'day';
            $expr = $this->dateBucket($col, $unit);
            $select[] = DB::raw("{$expr} as periode");
            $groupBy[] = DB::raw($expr);
        }

        foreach ((array) ($spec['group_by'] ?? []) as $g) {
            $gStr = (string) $g;
            if ($joinMeta !== null && $gStr === $joinMeta['alias']) {
                $jCol = "{$joinMeta['table']}.{$joinMeta['label_col']}";
                $select[] = "{$jCol} as {$joinMeta['alias']}";
                $groupBy[] = $jCol;

                continue;
            }
            $col = $qualify($check($gStr));
            $select[] = $col;
            $groupBy[] = $col;
        }

        $aggregates = (array) ($spec['aggregates'] ?? []);
        foreach ($aggregates as $i => $a) {
            if (! is_array($a)) {
                continue;
            }
            $fn = strtolower((string) ($a['fn'] ?? 'count'));
            if (! in_array($fn, self::AGG, true)) {
                throw new InvalidArgumentException("Fungsi '{$fn}' tidak dikenal.");
            }
            $col = (string) ($a['column'] ?? '');
            $alias = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($a['as'] ?? ''))) ?: "{$fn}_".($col !== '' ? $col : $i);

            if ($fn === 'count' && ($col === '' || $col === '*')) {
                $select[] = DB::raw("count(*) as {$alias}");
            } else {
                $qCol = $qualify($check($col));
                $select[] = DB::raw("{$fn}({$qCol}) as {$alias}");
            }
        }

        if ($select === []) {
            $cols = array_map($check, array_map('strval', (array) ($spec['columns'] ?? [])));
            $chosen = $cols !== [] ? $cols : $allowed;
            $select = array_map($qualify, $chosen);
            if ($joinMeta !== null) {
                $select[] = "{$joinMeta['table']}.{$joinMeta['label_col']} as {$joinMeta['alias']}";
            }
        } elseif ($aggregates === [] && $groupBy !== []) {
            $select[] = DB::raw('count(*) as jumlah');
        } elseif ($joinMeta !== null && $groupBy === [] && ! in_array("{$joinMeta['table']}.{$joinMeta['label_col']} as {$joinMeta['alias']}", $select, true)) {
            $select[] = "{$joinMeta['table']}.{$joinMeta['label_col']} as {$joinMeta['alias']}";
        }

        $q->select($select);
        if ($groupBy !== []) {
            $q->groupBy($groupBy);
        }

        foreach ((array) ($spec['order_by'] ?? []) as $o) {
            if (! is_array($o)) {
                continue;
            }
            $col = (string) ($o['column'] ?? '');
            $dir = strtolower((string) ($o['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
            if (
                $col === 'periode'
                || $col === 'jumlah'
                || ($joinMeta !== null && $col === $joinMeta['alias'])
                || preg_match('/^(count|sum|avg|min|max)_/', $col)
                || in_array($col, array_map(fn ($a) => is_array($a) ? ($a['as'] ?? null) : null, $aggregates), true)
            ) {
                $q->orderBy(DB::raw(preg_replace('/[^a-z0-9_]/', '', strtolower($col))), $dir);
            } else {
                $q->orderBy($qualify($check($col)), $dir);
            }
        }
        if ($dateGroup !== null && empty($spec['order_by'])) {
            $q->orderBy(DB::raw('periode'));
        }

        $limit = max(1, min(self::MAX_ROWS, (int) ($spec['limit'] ?? self::DEFAULT_LIMIT)));
        $rows = $q->limit($limit + 1)->get()->map(fn ($r): array => $this->clean((array) $r, $allowed))->all();
        $truncated = count($rows) > $limit;

        return [
            'table' => $table,
            'rows' => array_slice($rows, 0, $limit),
            'row_count' => min(count($rows), $limit),
            'truncated' => $truncated,
        ];
    }

    private function scoped(string $table, User $user): Builder
    {
        $q = DB::table($table);

        if ((self::TABLES[$table]['scope'] ?? null) === 'own_tasks') {
            // NOT pribadi hanya untuk pembuat dan penerimanya, juga bagi Owner.
            $q->where(fn (Builder $w) => $w->where("{$table}.is_private", false)
                ->orWhere("{$table}.created_by", $user->id)
                ->orWhereExists(fn ($r) => $r->selectRaw('1')->from('daily_task_recipients')
                    ->whereColumn('daily_task_recipients.daily_task_id', "{$table}.id")
                    ->where('daily_task_recipients.user_id', $user->id)));
            if ($user->userRole() === UserRole::Karyawan) {
                $q->where(fn (Builder $w) => $w->where("{$table}.assigned_to", $user->id)->orWhere("{$table}.created_by", $user->id));
            }
        }

        return $q;
    }

    private function dateBucket(string $col, string $unit): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return $unit === 'month' ? "strftime('%Y-%m', {$col})" : "date({$col})";
        }

        $local = "DATE_ADD({$col}, INTERVAL 7 HOUR)";

        return $unit === 'month' ? "DATE_FORMAT({$local}, '%Y-%m')" : "DATE({$local})";
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function clean(array $row, array $columns): array
    {
        foreach ($row as $k => $v) {
            if (is_string($v) && mb_strlen($v) > 180) {
                $row[$k] = mb_substr($v, 0, 180).'…';
            }
            if (is_string($v) && is_numeric($v) && ! in_array($k, $columns, true)) {
                $row[$k] = $v + 0;
            }
        }

        return $row;
    }
}
