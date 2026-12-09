<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiTokenUsage extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'provider',
        'model',
        'feature',
        'status',
        'prompt_tokens',
        'output_tokens',
        'thought_tokens',
        'total_tokens',
        'duration_ms',
        'http_status',
        'error_message',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'prompt_tokens' => 'integer',
            'output_tokens' => 'integer',
            'thought_tokens' => 'integer',
            'total_tokens' => 'integer',
            'duration_ms' => 'integer',
            'http_status' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function featureLabel(string $feature): string
    {
        return match ($feature) {
            'assistant.chat' => 'Chat Asisten AI',
            'assistant.briefing' => 'Update Harian AI',
            'assistant.ping' => 'Uji Koneksi Asisten',
            'live.insight' => 'Analisis LIVE dan Konten AI',
            'weekly.recap' => 'Rekap Mingguan AI',
            'customer.insight' => 'Analisis Pelanggan CRM',
            'dashboard.summary' => 'Ringkasan Eksekutif',
            'token.check' => 'Cek Token AI (Admin)',
            default => $feature,
        };
    }
}
