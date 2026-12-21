<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use App\Enums\UnifiedOrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OmnichannelOrder extends Model
{
    use RecordsHistory;

    /** Sumber angka potongan yang berasal dari laporan resmi marketplace. */
    public const OFFICIAL_FEE_SOURCES = ['tiktok_settled', 'tiktok_estimate', 'shopee_escrow'];

    protected $fillable = [
        'channel_id',
        'crm_customer_id',
        'external_order_id',
        'order_number',
        'status_unified',
        'status_raw',
        'subtotal',
        'discount_amount',
        'platform_fee',
        'shipping_cost',
        'gross_amount',
        'net_payout',
        'fee_source',
        'fee_synced_at',
        'is_sample',
        'voucher_code',
        'shipping_provider',
        'shipping_service',
        'airwaybill_number',
        'buyer_name',
        'buyer_phone',
        'shipping_city',
        'ordered_at',
        'shipped_at',
        'completed_at',
        'cancelled_at',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'status_unified' => UnifiedOrderStatus::class,
            'subtotal' => 'integer',
            'discount_amount' => 'integer',
            'platform_fee' => 'integer',
            'shipping_cost' => 'integer',
            'gross_amount' => 'integer',
            'net_payout' => 'integer',
            'fee_synced_at' => 'datetime',
            'is_sample' => 'boolean',
            'ordered_at' => 'datetime',
            'shipped_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'raw_payload' => 'array',
        ];
    }

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** @return BelongsTo<CrmCustomer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(CrmCustomer::class, 'crm_customer_id');
    }

    /** @return HasMany<OmnichannelOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OmnichannelOrderItem::class, 'omnichannel_order_id');
    }
}
