<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Host atau operator live, termasuk freelance. */
class LiveCrew extends Model
{
    use RecordsHistory;

    public const ROLE_HOST = 'host';

    public const ROLE_OPERATOR = 'operator';

    public const ROLES = [
        self::ROLE_HOST => 'Host',
        self::ROLE_OPERATOR => 'Operator',
    ];

    protected $fillable = ['name', 'role', 'is_freelance', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'is_freelance' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(LiveCrewShift::class);
    }

    public function slots(): HasMany
    {
        return $this->hasMany(LiveHostSlot::class);
    }
}
