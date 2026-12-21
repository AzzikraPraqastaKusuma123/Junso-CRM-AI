<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelPromotion extends Model
{
    use RecordsHistory;

    public const TYPE_PERCENTAGE = 'percentage';

    public const TYPE_FIXED_PRICE = 'fixed_price';

    public const TYPE_FLASH_SALE = 'flash_sale';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_ENDED = 'ended';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SYNC_FAILED = 'sync_failed';

    protected $fillable = [
        'channel_id',
        'title',
        'promo_type',
        'discount_percent',
        'purchase_limit',
        'starts_at',
        'ends_at',
        'status',
        'external_promo_id',
        'items_json',
        'last_sync_status',
        'last_sync_message',
        'last_synced_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'discount_percent' => 'integer',
            'purchase_limit' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'items_json' => 'array',
            'last_synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
