<?php

namespace App\Models;

use App\Enums\Permission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessRequest extends Model
{
    protected $attributes = ['status' => 'pending'];

    protected $fillable = ['user_id', 'permission', 'reason', 'status', 'admin_note', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return [
            'permission' => Permission::class,
            'decided_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
