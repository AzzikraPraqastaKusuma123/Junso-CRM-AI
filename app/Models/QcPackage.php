<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Paket yang wajib lolos QC sebelum diserahkan ke kurir. Tidak menyimpan data pribadi pembeli. */
class QcPackage extends Model
{
    public const STATUSES = ['baru', 'dipacking', 'tahan_qc', 'lolos_qc', 'diserahkan'];

    public const OPEN_STATUSES = ['baru', 'dipacking', 'tahan_qc'];

    protected $fillable = [
        'internal_code', 'source', 'live_session_id', 'omnichannel_order_id', 'order_ref', 'awb_expected', 'awb_scanned',
        'entered_at', 'ship_deadline_at', 'courier_cutoff_at', 'items', 'packer_user_id', 'checker_user_id',
        'proof_path', 'physical_check', 'status', 'hold_reason', 'packing_started_at', 'packed_at', 'passed_at', 'passed_by',
        'label_printed_at', 'handover_at', 'handover_scan_at', 'handover_by', 'is_dummy', 'dummy_scenario', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'entered_at' => 'datetime',
            'ship_deadline_at' => 'datetime',
            'courier_cutoff_at' => 'datetime',
            'packing_started_at' => 'datetime',
            'packed_at' => 'datetime',
            'passed_at' => 'datetime',
            'label_printed_at' => 'datetime',
            'handover_at' => 'datetime',
            'handover_scan_at' => 'datetime',
            'is_dummy' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function packer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'packer_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checker_user_id');
    }

    /** @return BelongsTo<OmnichannelOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OmnichannelOrder::class, 'omnichannel_order_id');
    }

    /** @return HasMany<QcPackageLog, $this> */
    public function logs(): HasMany
    {
        return $this->hasMany(QcPackageLog::class);
    }
}
