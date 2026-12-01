<?php

namespace App\Models;

use App\Enums\RfmSegment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrmCustomer extends Model
{
    protected $fillable = [
        'junso_user_id',
        'name',
        'phone_normalized',
        'email',
        'city',
        'province',
        'skin_type',
        'goals',
        'interest',
        'member_no',
        'membership_status',
        'points_balance',
        'orders_count',
        'total_spent',
        'last_order_at',
        'rfm_segment',
        'ai_notes',
    ];

    protected function casts(): array
    {
        return [
            'junso_user_id' => 'integer',
            'goals' => 'array',
            'points_balance' => 'integer',
            'orders_count' => 'integer',
            'total_spent' => 'integer',
            'last_order_at' => 'datetime',
            'rfm_segment' => RfmSegment::class,
        ];
    }

    /** @return HasMany<OmnichannelOrder, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(OmnichannelOrder::class, 'crm_customer_id')->latest('ordered_at');
    }

    public static function normalizePhone(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }

        if (str_starts_with($digits, '8')) {
            return '62'.$digits;
        }

        return $digits;
    }
}
