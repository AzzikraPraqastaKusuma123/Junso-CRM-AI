<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BoothEventItem extends Model
{
    protected $fillable = ['booth_event_id', 'master_sku_id', 'qty_allocated', 'qty_sold', 'qty_returned'];

    protected function casts(): array
    {
        return [
            'qty_allocated' => 'integer',
            'qty_sold' => 'integer',
            'qty_returned' => 'integer',
        ];
    }

    /** @return BelongsTo<BoothEvent, $this> */
    public function boothEvent(): BelongsTo
    {
        return $this->belongsTo(BoothEvent::class);
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function masterSku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class);
    }
}
