<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Kelompok kode voucher yang berbagi aturan yang sama (nominal, minimal
 * belanja, masa berlaku). Tiap kode di dalamnya sekali pakai.
 *
 * @property int $id
 * @property string $name
 * @property int $amount potongan rupiah atas subtotal produk
 * @property int $min_purchase minimal subtotal produk; 0 = tanpa minimal
 * @property Carbon|null $expires_on berlaku s.d. akhir hari ini (zona toko)
 * @property bool $is_active
 */
class VoucherBatch extends Model
{
    protected $fillable = ['name', 'amount', 'min_purchase', 'expires_on', 'is_active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'min_purchase' => 'integer',
            'expires_on' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<Voucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /**
     * Sudah lewat masa berlaku? Dibandingkan per tanggal di zona toko, jadi
     * "berlaku s.d. 31 Des" tetap sah sampai 23:59 waktu toko pada hari itu.
     */
    public function isExpired(): bool
    {
        if ($this->expires_on === null) {
            return false;
        }

        $today = now(config('store.timezone'))->toDateString();

        return $today > $this->expires_on->toDateString();
    }
}
