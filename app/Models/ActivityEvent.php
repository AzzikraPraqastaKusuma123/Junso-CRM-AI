<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['actor_id', 'module', 'action', 'message', 'public_message', 'link', 'target_user_id', 'target_role'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** Notifikasi yang boleh dilihat pengguna ini (bukan perubahannya sendiri). */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query
            ->where(fn (Builder $q) => $q->whereNull('actor_id')->orWhere('actor_id', '!=', $user->id))
            ->where(fn (Builder $q) => $q->whereNull('target_user_id')->orWhere('target_user_id', $user->id))
            ->where(fn (Builder $q) => $q->whereNull('target_role')->orWhere('target_role', $user->userRole()->value));
    }

    public function messageFor(User $user): string
    {
        return $user->canViewFinancialReports() || $this->public_message === null
            ? $this->message
            : $this->public_message;
    }
}
