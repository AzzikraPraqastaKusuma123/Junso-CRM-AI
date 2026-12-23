<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoyaltyClaim extends Model
{
    protected $fillable = [
        'claim_code',
        'omnichannel_order_id',
        'order_number',
        'channel_code',
        'crm_customer_id',
        'buyer_name',
        'phone_normalized',
        'email',
        'points_awarded',
        'voucher_code',
        'status',
        'claimed_at',
    ];

    protected function casts(): array
    {
        return [
            'points_awarded' => 'integer',
            'claimed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<OmnichannelOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OmnichannelOrder::class, 'omnichannel_order_id');
    }

    /** @return BelongsTo<CrmCustomer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(CrmCustomer::class, 'crm_customer_id');
    }
}
