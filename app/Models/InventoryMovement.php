<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryMovement extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'master_sku_id',
        'warehouse_id',
        'delta',
        'stock_after',
        'source',
        'reference_id',
        'note',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'delta' => 'integer',
            'stock_after' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function masterSku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
