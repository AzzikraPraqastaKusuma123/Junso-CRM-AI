<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Data Seller Center per produk dan periode. Nilai null berarti belum tersedia. */
class MarketplaceProductStat extends Model
{
    protected $fillable = [
        'channel_code', 'master_sku_id', 'product_ref', 'product_name', 'period_start', 'period_end',
        'impressions', 'clicks', 'orders_paid', 'orders_completed', 'units_sold', 'gmv', 'imported_by',
    ];

    protected function casts(): array
    {
        return ['period_start' => 'date', 'period_end' => 'date'];
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function sku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class, 'master_sku_id');
    }
}
