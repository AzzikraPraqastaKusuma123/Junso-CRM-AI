<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Komplain per SKU dan batch, tanpa data pribadi pembeli. */
class QcComplaint extends Model
{
    public const CATEGORIES = ['rusak', 'salah_kirim', 'kurang', 'kedaluwarsa', 'reaksi_kulit', 'lainnya'];

    protected $fillable = [
        'qc_package_id', 'sku', 'product_name', 'batch_code', 'channel', 'category', 'description',
        'reported_on', 'status', 'pic_user_id', 'follow_up', 'is_dummy', 'created_by',
    ];

    protected function casts(): array
    {
        return ['reported_on' => 'date', 'is_dummy' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function pic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pic_user_id');
    }
}
