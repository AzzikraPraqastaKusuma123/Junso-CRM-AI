<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Models\AffiliateTrackingLink;
use App\Models\AiProductFact;
use App\Models\AttendanceRecord;
use App\Models\BoothEvent;
use App\Models\ChannelListing;
use App\Models\ChannelPromotion;
use App\Models\ContentPlannerItem;
use App\Models\ContentPost;
use App\Models\ErpExpense;
use App\Models\LiveCrew;
use App\Models\LiveCrewShift;
use App\Models\LiveHostSlot;
use App\Models\LiveSchedule;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\PurchaseOrder;
use App\Models\RecordHistory;
use App\Models\SocialPost;
use App\Models\StockCheckout;
use App\Models\StockOpname;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Riwayat per baris data. Hanya perubahan oleh orang lewat rute input yang
 * dicatat; sinkron otomatis dari API tidak, supaya data tidak menumpuk.
 */
class RecordHistoryService
{
    /** alias => [kelas model, label tampilan] */
    public const TYPES = [
        'produk' => [MasterSku::class, 'Produk'],
        'pesanan' => [OmnichannelOrder::class, 'Pesanan'],
        'listing' => [ChannelListing::class, 'Listing Toko'],
        'promo' => [ChannelPromotion::class, 'Promo'],
        'biaya' => [ErpExpense::class, 'Biaya'],
        'po' => [PurchaseOrder::class, 'Purchase Order'],
        'opname' => [StockOpname::class, 'Stok Opname'],
        'checkout' => [StockCheckout::class, 'Checkout Stok'],
        'acara' => [BoothEvent::class, 'Acara Booth'],
        'gudang' => [Warehouse::class, 'Gudang'],
        'stok-gudang' => [WarehouseStock::class, 'Stok Gudang'],
        'form-affiliate' => [AffiliateForm::class, 'Formulir Affiliate'],
        'submission' => [AffiliateSubmission::class, 'Submission Affiliate'],
        'tracking-link' => [AffiliateTrackingLink::class, 'Tracking Link'],
        'rencana-konten' => [ContentPlannerItem::class, 'Rencana Konten'],
        'slot-live' => [LiveHostSlot::class, 'Slot Jadwal Live'],
        'crew-live' => [LiveCrew::class, 'Crew Live'],
        'shift-live' => [LiveCrewShift::class, 'Shift Live'],
        'jadwal-live' => [LiveSchedule::class, 'Jadwal Live Monitor'],
        'sesi-live' => [LiveSession::class, 'Sesi Live'],
        'konten' => [ContentPost::class, 'Konten'],
        'postingan' => [SocialPost::class, 'Postingan Social'],
        'fakta-produk' => [AiProductFact::class, 'Fakta Produk'],
        'akun' => [User::class, 'Akun Tim'],
        'absensi' => [AttendanceRecord::class, 'Absensi'],
    ];

    /** Kolom teknis yang tidak perlu dicatat. */
    private const IGNORED = [
        'id', 'created_at', 'updated_at', 'deleted_at', 'remember_token', 'password', 'raw_payload',
        'last_synced_at', 'synced_at', 'last_pushed_at', 'pushed_at', 'activity_seen_id',
        'last_seen_at', 'last_login_at', 'last_activity_at',
    ];

    /** Angka keuangan: hanya Owner yang melihat nilainya. */
    private const SENSITIVE = [
        'cost_price', 'unit_cost', 'hpp', 'cogs', 'landed_cost', 'total_cost', 'amount',
        'gross_amount', 'net_payout', 'platform_fee', 'subtotal', 'discount_amount',
        'shipping_cost', 'total_amount', 'gmv', 'actual_commission', 'estimated_commission',
        'unit_cost_hpp', 'loss_amount', 'packaging_cost',
    ];

    /** Data pribadi pelanggan: disembunyikan dari Administrator. */
    private const PII_FIELDS = [
        'buyer_name', 'buyer_phone', 'customer_name', 'customer_phone',
        'shipping_address', 'email', 'whatsapp', 'whatsapp_normalized', 'phone',
    ];

    private const FIELD_LABELS = [
        'name' => 'Nama', 'product_name' => 'Nama produk', 'sku' => 'SKU', 'price' => 'Harga jual',
        'cost_price' => 'HPP', 'stock_on_hand' => 'Stok', 'stock' => 'Stok', 'safety_buffer' => 'Batas aman',
        'is_active' => 'Aktif', 'is_sellable' => 'Dijual', 'status' => 'Status', 'title' => 'Judul',
        'description' => 'Keterangan', 'notes' => 'Catatan', 'note' => 'Catatan', 'quantity' => 'Jumlah',
        'qty' => 'Jumlah', 'amount' => 'Nominal', 'category' => 'Kategori', 'start_time' => 'Jam mulai',
        'end_time' => 'Jam selesai', 'date' => 'Tanggal', 'slot_date' => 'Tanggal', 'scheduled_at' => 'Jadwal',
        'expense_date' => 'Tanggal biaya', 'customer_name' => 'Nama pelanggan', 'customer_phone' => 'No. HP',
        'shipping_address' => 'Alamat', 'total_amount' => 'Total', 'email' => 'Email', 'role' => 'Peran',
        'is_enabled' => 'Aktif', 'starts_at' => 'Mulai', 'ends_at' => 'Selesai', 'discount_value' => 'Diskon',
        'host_name' => 'Host', 'platform' => 'Platform', 'caption' => 'Caption', 'location' => 'Lokasi',
    ];

    public function capture(Model $model, string $event): void
    {
        try {
            $user = auth()->user();
            if (! $user instanceof User) {
                return;
            }

            if (! app(ActivityService::class)->isRecordableRoute(request()->route()?->getName())) {
                return;
            }

            $alias = $this->aliasFor($model);
            if ($alias === null) {
                return;
            }

            $hidden = $model->getHidden();
            $changes = match ($event) {
                RecordHistory::EVENT_UPDATED => $this->diff($model, $hidden),
                RecordHistory::EVENT_CREATED => $this->snapshot($model, $hidden, 'new'),
                default => $this->snapshot($model, $hidden, 'old'),
            };

            if ($event === RecordHistory::EVENT_UPDATED && $changes === []) {
                return;
            }

            RecordHistory::query()->create([
                'auditable_type' => $alias,
                'auditable_id' => (int) $model->getKey(),
                'label' => mb_substr($this->labelFor($model, $event), 0, 200),
                'event' => $event,
                'actor_id' => $user->id,
                'actor_name' => mb_substr((string) $user->name, 0, 120),
                'route' => request()->route()?->getName(),
                'changes' => $changes,
            ]);
        } catch (Throwable) {
            // Riwayat tidak boleh menggagalkan perubahan datanya.
        }
    }

    /** @return list<array<string, mixed>> */
    public function forRecord(User $viewer, string $alias, int $id): array
    {
        if (! $this->canSeeType($viewer, $alias)) {
            return [];
        }

        return RecordHistory::query()
            ->where('auditable_type', $alias)
            ->where('auditable_id', $id)
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(fn (RecordHistory $h): array => $this->present($h, $viewer))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginated(User $viewer, array $filters, int $perPage = 30): array
    {
        $query = RecordHistory::query();
        if (! $this->isAdmin($viewer)) {
            $query->where('auditable_type', '!=', 'akun');
        }
        // Karyawan tidak melihat riwayat biaya, PO, maupun koreksi absensi.
        // Administrator boleh melihat jejak audit hapus/ubah dengan seluruh angka nominal disensor (SENSITIVE).
        if ($viewer->userRole() === UserRole::Karyawan) {
            $query->whereNotIn('auditable_type', ['biaya', 'po', 'absensi']);
        }
        // Data pesanan dan pelanggan berisi PII pembeli: tidak dibuka untuk Administrator.
        if ($this->isAdmin($viewer)) {
            $query->whereNotIn('auditable_type', ['pesanan', 'pelanggan']);
        }

        $type = $filters['type'] ?? null;
        if (is_string($type) && $this->canSeeType($viewer, $type)) {
            $query->where('auditable_type', $type);
        }

        $event = $filters['event'] ?? null;
        if (in_array($event, [RecordHistory::EVENT_CREATED, RecordHistory::EVENT_UPDATED, RecordHistory::EVENT_DELETED], true)) {
            $query->where('event', $event);
        }

        $actorId = $filters['actor_id'] ?? null;
        if (is_numeric($actorId)) {
            $query->where('actor_id', (int) $actorId);
        }

        $q = $filters['q'] ?? null;
        if (is_string($q) && trim($q) !== '') {
            $term = '%'.trim($q).'%';
            $query->where(fn (Builder $w) => $w->where('label', 'like', $term)->orWhere('actor_name', 'like', $term));
        }

        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            $value = $filters[$key] ?? null;
            if (is_string($value) && $value !== '') {
                try {
                    $date = Carbon::parse($value);
                    $query->where('created_at', $op, $key === 'from' ? $date->startOfDay() : $date->endOfDay());
                } catch (Throwable) {
                }
            }
        }

        $page = $query->latest('id')->paginate($perPage)->withQueryString();
        $page->through(fn (RecordHistory $h): array => $this->present($h, $viewer));

        $types = [];
        foreach (self::TYPES as $alias => [, $label]) {
            if ($this->canSeeType($viewer, $alias)) {
                $types[] = ['value' => $alias, 'label' => $label];
            }
        }

        return ['records' => $page, 'types' => $types];
    }

    public function canSeeType(User $viewer, string $alias): bool
    {
        if (! isset(self::TYPES[$alias])) {
            return false;
        }
        if ($alias === 'akun' && ! $this->isAdmin($viewer)) {
            return false;
        }
        if (in_array($alias, ['biaya', 'po', 'absensi'], true) && $viewer->userRole() === UserRole::Karyawan) {
            return false;
        }
        if (in_array($alias, ['pesanan', 'pelanggan'], true) && $this->isAdmin($viewer)) {
            return false;
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function present(RecordHistory $h, User $viewer): array
    {
        $canSeeMoney = $viewer->canViewFinancialReports();
        $isAdmin = $this->isAdmin($viewer);
        $fields = [];
        foreach ((array) $h->changes as $key => $pair) {
            $masked = (! $canSeeMoney && in_array($key, self::SENSITIVE, true))
                || ($isAdmin && in_array($key, self::PII_FIELDS, true));
            $fields[] = [
                'field' => self::FIELD_LABELS[$key] ?? ucfirst(str_replace('_', ' ', (string) $key)),
                'old' => array_key_exists('old', (array) $pair) ? ($masked ? 'disembunyikan' : $this->display($pair['old'])) : null,
                'new' => array_key_exists('new', (array) $pair) ? ($masked ? 'disembunyikan' : $this->display($pair['new'])) : null,
            ];
        }

        return [
            'id' => $h->id,
            'type' => $h->auditable_type,
            'type_label' => self::TYPES[$h->auditable_type][1] ?? $h->auditable_type,
            'record_id' => $h->auditable_id,
            'label' => $h->label,
            'event' => $h->event,
            'actor' => $h->actor_name ?? 'Sistem',
            'fields' => $fields,
            'created_at' => $h->created_at?->toIso8601String(),
        ];
    }

    private function aliasFor(Model $model): ?string
    {
        foreach (self::TYPES as $alias => [$class]) {
            if ($model instanceof $class) {
                return $alias;
            }
        }

        return null;
    }

    private function labelFor(Model $model, string $event): string
    {
        $attrs = $event === RecordHistory::EVENT_DELETED ? $model->getOriginal() : $model->getAttributes();
        $pick = fn (string $key): string => is_scalar($attrs[$key] ?? null) ? trim((string) $attrs[$key]) : '';

        $sku = $pick('sku');
        $name = $pick('name') !== '' ? $pick('name') : $pick('product_name');
        if ($sku !== '' && $name !== '') {
            return "{$sku} · {$name}";
        }

        foreach (['order_number', 'external_order_id', 'po_number', 'code', 'title', 'name', 'host_name', 'label', 'sku'] as $key) {
            if ($pick($key) !== '') {
                return $pick($key);
            }
        }

        return '#'.$model->getKey();
    }

    /**
     * @param  list<string>  $hidden
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function diff(Model $model, array $hidden): array
    {
        $out = [];
        foreach (array_keys($model->getChanges()) as $key) {
            if ($this->skip($key, $hidden)) {
                continue;
            }
            $old = $this->clip($model->getOriginal($key));
            $new = $this->clip($model->getAttribute($key));
            if ($old === $new) {
                continue;
            }
            $out[$key] = ['old' => $old, 'new' => $new];
        }

        return $out;
    }

    /**
     * @param  list<string>  $hidden
     * @return array<string, array<string, mixed>>
     */
    private function snapshot(Model $model, array $hidden, string $side): array
    {
        $keys = array_keys($side === 'new' ? $model->getAttributes() : $model->getRawOriginal());
        $out = [];
        foreach ($keys as $key) {
            if ($this->skip($key, $hidden)) {
                continue;
            }
            $value = $side === 'new' ? $model->getAttribute($key) : $model->getOriginal($key);
            if ($value === null || $value === '') {
                continue;
            }
            $out[$key] = [$side => $this->clip($value)];
            if (count($out) >= 15) {
                break;
            }
        }

        return $out;
    }

    /** @param  list<string>  $hidden */
    private function skip(string $key, array $hidden): bool
    {
        return in_array($key, self::IGNORED, true)
            || in_array($key, $hidden, true)
            || str_ends_with($key, '_token')
            || str_ends_with($key, '_secret')
            || str_contains($key, 'password')
            || str_contains($key, 'api_key');
    }

    private function clip(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i');
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        if (is_string($value)) {
            return mb_substr($value, 0, 200);
        }

        return $value;
    }

    private function display(mixed $value): string
    {
        return match (true) {
            $value === null || $value === '' => 'kosong',
            $value === true => 'Ya',
            $value === false => 'Tidak',
            default => (string) $value,
        };
    }

    private function isAdmin(User $viewer): bool
    {
        return $viewer->userRole() === UserRole::Administrator;
    }
}
