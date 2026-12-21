<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu acara event. Stoknya diambil dari gudang Acara Event dan harus diinput sebelum acara dimulai.
 */
class BoothEvent extends Model
{
    use RecordsHistory;

    public const PREPARING = 'persiapan';

    public const RUNNING = 'berjalan';

    public const CLOSED = 'selesai';

    public const STATUS_LABELS = [
        self::PREPARING => 'Persiapan',
        self::RUNNING => 'Berjalan',
        self::CLOSED => 'Selesai',
    ];

    protected $fillable = [
        'code',
        'name',
        'location',
        'starts_on',
        'ends_on',
        'note',
        'status',
        'created_by',
        'started_by',
        'started_at',
        'closed_by',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'started_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status !== self::CLOSED;
    }

    /** @return HasMany<BoothEventItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(BoothEventItem::class);
    }

    /** @return HasMany<BoothEventStockLog, $this> */
    public function stockLogs(): HasMany
    {
        return $this->hasMany(BoothEventStockLog::class);
    }

    /** @return HasMany<StockCheckout, $this> */
    public function checkouts(): HasMany
    {
        return $this->hasMany(StockCheckout::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
