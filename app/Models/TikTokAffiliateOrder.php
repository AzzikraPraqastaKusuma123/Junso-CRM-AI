<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TikTokAffiliateOrder extends Model
{
    protected $table = 'tiktok_affiliate_orders';

    protected $fillable = [
        'channel_id',
        'affiliate_submission_id',
        'master_sku_id',
        'external_order_id',
        'external_line_id',
        'creator_username',
        'creator_username_normalized',
        'creator_open_id',
        'product_id',
        'product_name',
        'sku_id',
        'seller_sku',
        'content_type',
        'content_id',
        'collaboration_type',
        'order_status',
        'quantity',
        'gross_amount',
        'commission_rate_bps',
        'estimated_commission',
        'actual_commission',
        'ordered_at',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'gross_amount' => 'integer',
            'commission_rate_bps' => 'integer',
            'estimated_commission' => 'integer',
            'actual_commission' => 'integer',
            'ordered_at' => 'datetime',
            'raw_payload' => 'array',
        ];
    }

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** @return BelongsTo<AffiliateSubmission, $this> */
    public function affiliateSubmission(): BelongsTo
    {
        return $this->belongsTo(AffiliateSubmission::class);
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function masterSku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class);
    }

    public static function normalizeHandle(?string $raw): ?string
    {
        $clean = strtolower(trim((string) $raw));
        if ($clean === '' || str_contains($clean, 'belum') || $clean === '-' || $clean === 'tidak ada') {
            return null;
        }

        $clean = ltrim($clean, '@');
        $clean = preg_replace('/\s+/', '', $clean) ?? '';

        return strlen($clean) >= 2 ? mb_substr($clean, 0, 120) : null;
    }

    public function isCancelled(): bool
    {
        $status = strtoupper((string) $this->order_status);

        return in_array($status, ['CANCELLED', 'CANCELED', 'REFUNDED', 'INELIGIBLE', 'FAILED'], true);
    }

    public function commissionPercent(): float
    {
        return round($this->commission_rate_bps / 100, 2);
    }

    public function contentTypeLabel(): string
    {
        return match (strtoupper((string) $this->content_type)) {
            'VIDEO', 'SHORT_VIDEO' => 'Video',
            'LIVE', 'LIVESTREAM' => 'LIVE',
            'SHOWCASE', 'PRODUCT_CARD', 'SHOP_TAB' => 'Etalase',
            default => $this->content_type ? ucfirst(strtolower((string) $this->content_type)) : 'TikTok',
        };
    }

    public function creatorProfileUrl(): ?string
    {
        $handle = $this->creator_username_normalized ?: self::normalizeHandle($this->creator_username);
        if ($handle === null || preg_match('/^[a-z0-9._]{2,40}$/', $handle) !== 1) {
            return null;
        }

        return 'https://www.tiktok.com/@'.$handle;
    }
}
