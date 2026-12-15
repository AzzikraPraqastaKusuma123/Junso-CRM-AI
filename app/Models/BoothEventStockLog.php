<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BoothEventStockLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['booth_event_id', 'master_sku_id', 'qty', 'user_id', 'note'];

    protected function casts(): array
    {
        return ['qty' => 'integer'];
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function masterSku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
