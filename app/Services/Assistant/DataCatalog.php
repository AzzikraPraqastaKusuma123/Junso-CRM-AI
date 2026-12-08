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
 * Semua tabel bisnis terdaftar di sini agar asisten bisa menjawab apa pun
 * tentang isi database, tetapi hanya lewat kolom yang diizinkan:
 *  - Kolom uang ("money") hanya untuk Owner.
 *  - Kolom data pribadi ("pii": telepon) hanya untuk Owner.
 *  - Kredensial, token, password, payload mentah, dan pengaturan tidak
 *    pernah terdaftar sehingga tidak mungkin terbaca.
 *  - Administrator hanya melihat tabel sistem.
 *
 * Pembacaan selalu lewat query builder (tanpa SQL mentah dari model AI),
 * dibatasi 100 baris.
 */
class DataCatalog
{
    public const MAX_ROWS = 100;

    /**
     * roles: peran yang boleh membaca tabel.
     * cols: kolom yang boleh dibaca semua peran tersebut.
     * money / pii: kolom tambahan khusus Owner.
     * scope: pembatasan baris untuk Karyawan.
     *
     * @var array<string, array{label: string, roles: list<string>, cols: list<string>, money?: list<string>, pii?: list<string>, owner_only_cols?: list<string>, scope?: string}>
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
            'label' => 'Pesanan semua toko (status_unified: unpaid, ready_to_ship, processing, shipped, completed, cancelled. Lunas = ready_to_ship, processing, shipped, completed)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'channel_id', 'crm_customer_id', 'external_order_id', 'order_number', 'status_unified', 'status_raw', 'voucher_code', 'shipping_provider', 'shipping_service', 'airwaybill_number', 'buyer_name', 'shipping_city', 'ordered_at', 'shipped_at', 'completed_at', 'cancelled_at'],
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
            'label' => 'Toko/kanal penjualan (web_junso, shopee, tiktok)',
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
            'label' => 'Pelanggan (segmen RFM, jumlah order, member)',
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
            'label' => 'Batch stok & tanggal kedaluwarsa',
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
            'label' => 'Sesi Live (penonton, klik, order, pcs, host)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'created_by', 'platform', 'host_name', 'title', 'started_at', 'ended_at', 'viewers_total', 'peak_viewers', 'avg_watch_seconds', 'product_clicks', 'orders_count', 'units_sold', 'notes', 'source'],
            'money' => ['gmv', 'ad_spend'],
        ],
        'live_session_products' => [
            'label' => 'Produk terjual per sesi Live',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'live_session_id', 'master_sku_id', 'units_sold'],
        ],
        'content_posts' => [
            'label' => 'Konten/video (views, like, share, klik, order, pilar)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'created_by', 'platform', 'title', 'url', 'pillar', 'posted_at', 'views', 'likes', 'comments', 'shares', 'product_clicks', 'orders_count', 'units_sold', 'notes', 'source'],
            'money' => ['gmv', 'ad_spend'],
        ],
        'content_post_products' => [
            'label' => 'Produk terjual per konten',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'content_post_id', 'master_sku_id', 'units_sold'],
        ],
        'daily_tasks' => [
            'label' => 'NOT / tugas harian (status, prioritas, tenggat)',
            'roles' => ['owner', 'karyawan'],
            'cols' => ['id', 'created_by', 'assigned_to', 'title', 'description', 'category', 'priority', 'status', 'task_date', 'due_time', 'is_pinned_note', 'submitted_at', 'completed_at', 'created_at'],
            'scope' => 'own_tasks',
        ],
        'erp_expenses' => [
            'label' => 'Biaya operasional & iklan',
            'roles' => ['owner'],
            'cols' => ['id', 'expense_date', 'category', 'channel_id', 'title', 'amount', 'note', 'created_by'],
        ],
        'sync_logs' => [
            'label' => 'Log sinkronisasi toko (berhasil/gagal)',
            'roles' => ['owner', 'karyawan', 'administrator'],
            'cols' => ['id', 'channel_id', 'direction', 'topic', 'external_id', 'status', 'message', 'created_at'],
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
        // Administrator mengelola akun: boleh melihat email & login terakhir.
        if ($role === UserRole::Owner || $role === UserRole::Administrator) {
            $cols = [...$cols, ...($def['owner_only_cols'] ?? [])];
        }
        if ($role === UserRole::Owner) {
            $cols = [...$cols, ...($def['money'] ?? []), ...($def['pii'] ?? [])];
        }

        return array_values(array_unique($cols));
    }

    /**
     * Ringkasan katalog untuk peran ini: tabel, keterangan, jumlah baris, kolom.
     *
     * @return list<array{table: string, label: string, rows: int, columns: list<string>}>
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

            $out[] = [
                'table' => $table,
                'label' => $def['label'],
                'rows' => (int) $this->scoped($table, $user)->count(),
                'columns' => array_values(array_filter($cols, fn (string $c): bool => Schema::hasColumn($table, $c))),
            ];
        }

        return $out;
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

        foreach ((array) ($spec['filters'] ?? []) as $f) {
            if (! is_array($f)) {
                continue;
            }
            $col = $check((string) ($f['column'] ?? ''));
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

        // Pengelompokan per hari/bulan untuk tren.
        $dateGroup = is_array($spec['group_by_date'] ?? null) ? $spec['group_by_date'] : null;
        if ($dateGroup !== null) {
            $col = $check((string) ($dateGroup['column'] ?? ''));
            $unit = ($dateGroup['unit'] ?? 'day') === 'month' ? 'month' : 'day';
            $expr = $this->dateBucket($col, $unit);
            $select[] = DB::raw("{$expr} as periode");
            $groupBy[] = DB::raw($expr);
        }

        foreach ((array) ($spec['group_by'] ?? []) as $g) {
            $col = $check((string) $g);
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
                $col = $check($col);
                $select[] = DB::raw("{$fn}({$col}) as {$alias}");
            }
        }

        if ($select === []) {
            $cols = array_map($check, array_map('strval', (array) ($spec['columns'] ?? [])));
            $select = $cols !== [] ? $cols : $allowed;
        } elseif ($aggregates === [] && $groupBy !== []) {
            $select[] = DB::raw('count(*) as jumlah');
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
            // Boleh mengurutkan memakai alias agregat/periode yang baru dibuat.
            if ($col === 'periode' || $col === 'jumlah' || preg_match('/^(count|sum|avg|min|max)_/', $col) || in_array($col, array_map(fn ($a) => is_array($a) ? ($a['as'] ?? null) : null, $aggregates), true)) {
                $q->orderBy(DB::raw(preg_replace('/[^a-z0-9_]/', '', strtolower($col))), $dir);
            } else {
                $q->orderBy($check($col), $dir);
            }
        }
        if ($dateGroup !== null && empty($spec['order_by'])) {
            $q->orderBy(DB::raw('periode'));
        }

        $limit = max(1, min(self::MAX_ROWS, (int) ($spec['limit'] ?? 50)));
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

        // Karyawan hanya melihat tugas yang dibuat untuk/oleh dirinya.
        if ((self::TABLES[$table]['scope'] ?? null) === 'own_tasks' && $user->userRole() === UserRole::Karyawan) {
            $q->where(fn (Builder $w) => $w->where('assigned_to', $user->id)->orWhere('created_by', $user->id));
        }

        return $q;
    }

    private function dateBucket(string $col, string $unit): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return $unit === 'month' ? "strftime('%Y-%m', {$col})" : "date({$col})";
        }

        // Kolom waktu disimpan UTC; kelompokkan menurut tanggal WIB.
        $local = "DATE_ADD({$col}, INTERVAL 7 HOUR)";

        return $unit === 'month' ? "DATE_FORMAT({$local}, '%Y-%m')" : "DATE({$local})";
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function clean(array $row, array $columns): array
    {
        foreach ($row as $k => $v) {
            if (is_string($v) && mb_strlen($v) > 300) {
                $row[$k] = mb_substr($v, 0, 300).'…';
            }
            if (is_string($v) && is_numeric($v) && ! in_array($k, $columns, true)) {
                $row[$k] = $v + 0;
            }
        }

        return $row;
    }
}
