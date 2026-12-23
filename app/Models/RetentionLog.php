<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RetentionLog extends Model
{
    protected $fillable = [
        'retention_campaign_id',
        'crm_customer_id',
        'omnichannel_order_id',
        'phone',
        'voucher_code',
        'message_body',
        'status',
        'error_message',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<RetentionCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(RetentionCampaign::class, 'retention_campaign_id');
    }

    /** @return BelongsTo<CrmCustomer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(CrmCustomer::class, 'crm_customer_id');
    }
}
