<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SkuBundleItem extends Model
{
    protected $fillable = ['bundle_sku_id', 'component_sku_id', 'qty'];

    protected function casts(): array
    {
        return ['qty' => 'integer'];
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function bundle(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class, 'bundle_sku_id');
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class, 'component_sku_id');
    }
}
