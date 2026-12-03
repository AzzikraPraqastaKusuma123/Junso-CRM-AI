<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockBatch extends Model
{
    protected $fillable = [
        'master_sku_id',
        'purchase_order_id',
        'batch_code',
        'expired_at',
        'qty_initial',
        'qty_remaining',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'expired_at' => 'date',
            'qty_initial' => 'integer',
            'qty_remaining' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function masterSku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class);
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }
}
