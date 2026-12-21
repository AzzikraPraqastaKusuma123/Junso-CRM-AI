<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockCheckout extends Model
{
    use RecordsHistory;

    public const WAITING = 'menunggu';

    public const DONE = 'selesai';

    public const CANCELLED = 'batal';

    public const STATUS_LABELS = [
        self::WAITING => 'Menunggu konfirmasi',
        self::DONE => 'Selesai',
        self::CANCELLED => 'Dibatalkan',
    ];

    protected $fillable = [
        'checkout_number',
        'buyer_name',
        'buyer_phone',
        'warehouse_id',
        'booth_event_id',
        'payment_method',
        'omnichannel_order_id',
        'status',
        'note',
        'total_qty',
        'total_amount',
        'created_by',
        'completed_by',
        'completed_at',
        'cancelled_by',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'total_qty' => 'integer',
            'total_amount' => 'integer',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return HasMany<StockCheckoutItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StockCheckoutItem::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<BoothEvent, $this> */
    public function boothEvent(): BelongsTo
    {
        return $this->belongsTo(BoothEvent::class);
    }

    /** @return BelongsTo<OmnichannelOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OmnichannelOrder::class, 'omnichannel_order_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
