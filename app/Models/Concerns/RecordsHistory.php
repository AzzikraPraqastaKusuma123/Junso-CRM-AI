<?php

namespace App\Models\Concerns;

use App\Models\RecordHistory;
use App\Services\RecordHistoryService;
use Illuminate\Database\Eloquent\Model;

/** Catat otomatis siapa membuat, mengubah, dan menghapus baris data ini. */
trait RecordsHistory
{
    public static function bootRecordsHistory(): void
    {
        static::created(fn (Model $model) => app(RecordHistoryService::class)->capture($model, RecordHistory::EVENT_CREATED));
        static::updated(fn (Model $model) => app(RecordHistoryService::class)->capture($model, RecordHistory::EVENT_UPDATED));
        static::deleted(fn (Model $model) => app(RecordHistoryService::class)->capture($model, RecordHistory::EVENT_DELETED));
    }
}
