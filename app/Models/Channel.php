<?php

namespace App\Models;

use App\Enums\ChannelCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Channel extends Model
{
    protected $fillable = [
        'code',
        'name',
        'shop_name',
        'external_shop_id',
        'mode',
        'credentials',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'is_active',
        'last_synced_at',
    ];

    protected $hidden = [
        'credentials',
        'access_token',
        'refresh_token',
    ];

    protected function casts(): array
    {
        return [
            'code' => ChannelCode::class,
            'credentials' => 'encrypted:array',
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'is_active' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    /** @return HasMany<ChannelListing, $this> */
    public function listings(): HasMany
    {
        return $this->hasMany(ChannelListing::class);
    }

    /** @return HasMany<OmnichannelOrder, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(OmnichannelOrder::class);
    }
}
