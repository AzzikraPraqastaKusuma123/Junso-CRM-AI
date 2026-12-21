<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Kreator yang dihubungi tim affiliate. handle_key unik agar kontak pertama tidak terhitung dua kali. */
class AffiliateContact extends Model
{
    protected $fillable = [
        'handle', 'handle_key', 'platform', 'contact_channel', 'whatsapp_normalized', 'pic_user_id',
        'first_contacted_at', 'responded_at', 'form_submitted_at', 'affiliate_submission_id',
        'next_follow_up_on', 'outcome', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'first_contacted_at' => 'datetime',
            'responded_at' => 'datetime',
            'form_submitted_at' => 'datetime',
            'next_follow_up_on' => 'date',
        ];
    }

    public static function keyFor(string $handle): string
    {
        return mb_substr(ltrim(mb_strtolower(trim($handle)), '@'), 0, 100);
    }

    /** @return BelongsTo<User, $this> */
    public function pic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pic_user_id');
    }

    /** @return HasMany<AffiliateContactFollowup, $this> */
    public function followups(): HasMany
    {
        return $this->hasMany(AffiliateContactFollowup::class);
    }
}
