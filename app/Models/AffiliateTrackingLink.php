<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class AffiliateTrackingLink extends Model
{
    use RecordsHistory;

    public const CHANNELS = [
        'tiktok' => 'TikTok Shop',
        'web_junso' => 'Website junso.id',
        'shopee' => 'Shopee',
        'instagram' => 'Instagram',
        'whatsapp' => 'WhatsApp',
    ];

    protected $fillable = [
        'code',
        'affiliate_submission_id',
        'master_sku_id',
        'creator_username',
        'title',
        'channel',
        'destination_url',
        'tiktok_share_link',
        'tiktok_material_id',
        'tiktok_link_status',
        'tiktok_link_note',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'clicks_total',
        'unique_clicks',
        'last_clicked_at',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'clicks_total' => 'integer',
            'unique_clicks' => 'integer',
            'last_clicked_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<AffiliateSubmission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(AffiliateSubmission::class, 'affiliate_submission_id');
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function sku(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class, 'master_sku_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<AffiliateLinkClick, $this> */
    public function clicks(): HasMany
    {
        return $this->hasMany(AffiliateLinkClick::class, 'affiliate_tracking_link_id');
    }

    public function channelLabel(): string
    {
        return self::CHANNELS[$this->channel] ?? ucfirst((string) $this->channel);
    }

    public function trackingUrl(): string
    {
        $customHost = trim((string) config('services.public_forms.host', ''));
        if ($customHost !== '') {
            $base = str_starts_with($customHost, 'http://') || str_starts_with($customHost, 'https://')
                ? rtrim($customHost, '/')
                : 'https://'.rtrim($customHost, '/');

            return $base.'/t/'.$this->code;
        }

        if (! app()->runningInConsole() && app()->bound('request')) {
            $req = request();
            $forwardedHost = trim((string) $req->headers->get('X-Forwarded-Host', ''));
            $host = $forwardedHost !== '' ? explode(',', $forwardedHost)[0] : $req->getHttpHost();
            $isHttps = $req->isSecure()
                || strtolower((string) $req->headers->get('X-Forwarded-Proto')) === 'https';
            $scheme = $isHttps ? 'https' : $req->getScheme();

            if ($host !== '') {
                return "{$scheme}://".trim($host).'/t/'.$this->code;
            }
        }

        return url('/t/'.$this->code);
    }

    /**
     * URL akhir untuk redirect: utamakan tiktok_share_link asli (jika ada),
     * dan tambahkan parameter UTM secara aman untuk URL web non-signature.
     */
    public function resolvedRedirectUrl(): string
    {
        $target = trim((string) ($this->tiktok_share_link ?: $this->destination_url));
        if ($target === '') {
            return 'https://junso.id';
        }

        // Jangan modifikasi link resmi dari TikTok API (mis. undangan affiliate-id.tokopedia.com)
        // maupun link pendek TikTok/Shopee yang punya signature token.
        $host = strtolower((string) parse_url($target, PHP_URL_HOST));
        if (
            trim((string) $this->tiktok_share_link) !== ''
            || str_contains($host, 'tokopedia.com')
            || str_contains($host, 'tiktok.com')
            || str_contains($host, 'tiktokshop.com')
            || str_contains($host, 'shp.ee')
            || str_contains($host, 's.shopee')
        ) {
            return $target;
        }

        $params = array_filter([
            'utm_source' => $this->utm_source ?: 'affiliate',
            'utm_medium' => $this->utm_medium ?: 'social',
            'utm_campaign' => $this->utm_campaign ?: null,
            'aff' => $this->code,
        ], static fn ($v) => $v !== null && $v !== '');

        if ($params === []) {
            return $target;
        }

        $sep = str_contains($target, '?') ? '&' : '?';

        return $target.$sep.http_build_query($params);
    }

    public function whatsappShareUrl(): ?string
    {
        $digits = (string) ($this->submission?->whatsapp_normalized ?? '');
        if ($digits === '' || strlen($digits) < 9) {
            return null;
        }
        $name = $this->submission?->full_name ?: 'Kak';
        $msg = "Halo Kak {$name}, ini link pelacak affiliate JUNSO khusus Kakak untuk *{$this->title}*:\n{$this->trackingUrl()}\n\nSetiap klik dari link ini otomatis tercatat real-time di sistem JUNSO. Semangat promosi!";

        return 'https://wa.me/'.$digits.'?text='.rawurlencode($msg);
    }

    public static function generateUniqueCode(?string $hint = null): string
    {
        $prefix = Str::slug((string) $hint, '-');
        $prefix = preg_replace('/[^a-z0-9-]+/', '', $prefix) ?? '';
        $prefix = mb_substr(trim($prefix, '-'), 0, 14);

        for ($i = 0; $i < 12; $i++) {
            $suffix = Str::lower(Str::random(5));
            $candidate = $prefix !== '' ? "{$prefix}-{$suffix}" : "junso-{$suffix}";
            if (! self::query()->where('code', $candidate)->exists()) {
                return $candidate;
            }
        }

        return 'aff-'.Str::lower(Str::random(8));
    }
}
