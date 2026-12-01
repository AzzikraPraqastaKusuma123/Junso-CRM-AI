<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OmnichannelOrderItem extends Model
{
    protected $fillable = [
        'omnichannel_order_id',
        'master_sku_id',
        'sku',
        'product_name',
        'variant_name',
        'qty',
        'unit_price',
        'line_total',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'unit_price' => 'integer',
            'line_total' => 'integer',
        ];
    }

    /** @return BelongsTo<OmnichannelOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OmnichannelOrder::class, 'omnichannel_order_id');
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function masterSku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class);
    }
}
