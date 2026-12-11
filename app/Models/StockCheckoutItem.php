<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockCheckoutItem extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'stock_checkout_id',
        'master_sku_id',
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

    /** @return BelongsTo<StockCheckout, $this> */
    public function checkout(): BelongsTo
    {
        return $this->belongsTo(StockCheckout::class, 'stock_checkout_id');
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function masterSku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class);
    }
}
