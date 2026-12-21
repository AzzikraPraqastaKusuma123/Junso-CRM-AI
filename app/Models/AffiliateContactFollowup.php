<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AffiliateContactFollowup extends Model
{
    protected $fillable = ['affiliate_contact_id', 'user_id', 'note', 'followed_up_at'];

    protected function casts(): array
    {
        return ['followed_up_at' => 'datetime'];
    }

    /** @return BelongsTo<AffiliateContact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(AffiliateContact::class, 'affiliate_contact_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
