<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Satu kode voucher sekali pakai. order_id terisi = sedang/sudah dipakai
 * pesanan itu; dilepas (null) lagi bila pesanannya dibatalkan.
 *
 * @property int $id
 * @property int $voucher_batch_id
 * @property string $code
 * @property string|null $partner
 * @property int|null $order_id
 * @property Carbon|null $used_at
 */
class Voucher extends Model
{
    protected $fillable = ['voucher_batch_id', 'code', 'partner', 'order_id', 'used_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<VoucherBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(VoucherBatch::class, 'voucher_batch_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @param  Builder<Voucher>  $query */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->whereNull('order_id');
    }

    /** @param  Builder<Voucher>  $query */
    public function scopeUsed(Builder $query): Builder
    {
        return $query->whereNotNull('order_id');
    }

    /** Format simpan & cocokkan: huruf besar, tanpa spasi. */
    public static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $code));
    }
}
