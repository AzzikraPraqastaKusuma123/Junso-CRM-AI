<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReturnInspection extends Model
{
    protected $fillable = [
        'qc_complaint_id',
        'omnichannel_order_id',
        'channel_code',
        'external_return_id',
        'order_number',
        'master_sku_id',
        'sku',
        'product_name',
        'qty',
        'condition',
        'disposition',
        'unit_cost_hpp',
        'loss_amount',
        'notes',
        'inspected_by',
        'inspected_at',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'unit_cost_hpp' => 'integer',
            'loss_amount' => 'integer',
            'inspected_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function masterSku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class);
    }

    /** @return BelongsTo<OmnichannelOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OmnichannelOrder::class, 'omnichannel_order_id');
    }

    /** @return BelongsTo<User, $this> */
    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspected_by');
    }
}
