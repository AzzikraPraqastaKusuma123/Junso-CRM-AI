<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AffiliateAutoChatSetting extends Model
{
    public const MODE_SEMI_AUTO = 'semi_auto';

    public const MODE_FULL_AUTO = 'full_auto';

    public const DEFAULT_TOPICS = [
        'pendaftaran',
        'komisi',
        'produk',
        'sampel',
        'cara_pakai',
    ];

    public const DEFAULT_ESCALATION_KEYWORDS = [
        'ratecard',
        'rate card',
        'fee',
        'bayaran',
        'endorse',
        'paid promote',
        'kontrak',
        'komplain',
        'rusak',
        'pecah',
        'retur',
        'refund',
        'batal',
        'marah',
    ];

    protected $fillable = [
        'channel_code',
        'brand_name',
        'form_url',
        'whatsapp_contact',
        'commission_summary',
        'sample_policy',
        'offer_highlights',
        'default_product_id',
        'default_target_collaboration_id',
        'extra_instructions',
        'template_outreach',
        'template_followup',
        'template_sample_reminder',
        'attach_card_type',
        'ai_personalize_outreach',
        'outreach_enabled',
        'auto_reply_enabled',
        'auto_reply_mode',
        'daily_outreach_limit',
        'max_initial_messages',
        'followup_delay_days',
        'human_pause_hours',
        'active_hours_start',
        'active_hours_end',
        'allowed_topics_json',
        'escalation_keywords_json',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'ai_personalize_outreach' => 'boolean',
            'outreach_enabled' => 'boolean',
            'auto_reply_enabled' => 'boolean',
            'daily_outreach_limit' => 'integer',
            'max_initial_messages' => 'integer',
            'followup_delay_days' => 'integer',
            'human_pause_hours' => 'integer',
            'allowed_topics_json' => 'array',
            'escalation_keywords_json' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return list<string> */
    public function allowedTopics(): array
    {
        $raw = $this->allowed_topics_json;

        return is_array($raw) && $raw !== []
            ? array_values(array_unique(array_map('strval', $raw)))
            : self::DEFAULT_TOPICS;
    }

    /** @return list<string> */
    public function escalationKeywords(): array
    {
        $raw = $this->escalation_keywords_json;

        return is_array($raw) && $raw !== []
            ? array_values(array_unique(array_filter(array_map(fn ($v): string => mb_strtolower(trim((string) $v)), $raw))))
            : self::DEFAULT_ESCALATION_KEYWORDS;
    }
}
