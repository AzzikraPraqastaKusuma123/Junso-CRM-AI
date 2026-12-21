<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelListing extends Model
{
    use RecordsHistory;

    protected $fillable = [
        'channel_id',
        'master_sku_id',
        'external_product_id',
        'external_variant_id',
        'external_sku',
        'external_name',
        'channel_price',
        'promo_price',
        'sync_stock',
        'is_active',
        'last_synced_stock',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'channel_price' => 'integer',
            'promo_price' => 'integer',
            'sync_stock' => 'boolean',
            'is_active' => 'boolean',
            'last_synced_stock' => 'integer',
            'last_synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function masterSku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class);
    }
}
