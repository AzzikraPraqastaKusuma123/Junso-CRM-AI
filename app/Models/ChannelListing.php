<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelListing extends Model
{
    protected $fillable = [
        'channel_id',
        'master_sku_id',
        'external_product_id',
        'external_variant_id',
        'external_sku',
        'external_name',
        'channel_price',
        'sync_stock',
        'last_synced_stock',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'channel_price' => 'integer',
            'sync_stock' => 'boolean',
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
