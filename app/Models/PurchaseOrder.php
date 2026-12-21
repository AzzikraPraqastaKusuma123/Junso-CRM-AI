<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrder extends Model
{
    use RecordsHistory;

    protected $fillable = [
        'po_number',
        'supplier_name',
        'status',
        'expected_date',
        'received_at',
        'total_cost',
        'note',
        'created_by',
        'received_by',
    ];

    protected function casts(): array
    {
        return [
            'expected_date' => 'date',
            'received_at' => 'datetime',
            'total_cost' => 'integer',
        ];
    }

    /** @return HasMany<PurchaseOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
