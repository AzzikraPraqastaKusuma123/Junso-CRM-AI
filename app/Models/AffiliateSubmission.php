<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AffiliateSubmission extends Model
{
    use RecordsHistory;

    public const STATUSES = [
        'baru' => 'Baru Masuk',
        'join_whatsapp' => 'Join WhatsApp',
        'aktif' => 'Aktif',
        'vip' => 'Affiliate VIP',
        'nonaktif' => 'Nonaktif',
    ];

    public const VERIFY_STATUSES = [
        'verified' => 'Akun Valid (TikTok Shop)',
        'not_found' => 'Tidak Ditemukan / Cek Manual',
        'no_handle' => 'Belum Punya Akun TikTok',
        'scope_missing' => 'Butuh Scope Creator Marketplace',
        'pending' => 'Menunggu Verifikasi',
        'error' => 'Gagal Cek Sementara',
    ];

    protected $fillable = [
        'reference_code',
        'affiliate_form_id',
        'full_name',
        'age',
        'whatsapp',
        'whatsapp_normalized',
        'tiktok_username',
        'tiktok_verify_status',
        'tiktok_creator_id',
        'tiktok_nickname',
        'tiktok_avatar_url',
        'tiktok_creator_level',
        'tiktok_followers',
        'tiktok_avg_video_views',
        'tiktok_avg_live_views',
        'tiktok_creator_gmv',
        'tiktok_verify_note',
        'tiktok_verified_at',
        'tiktok_screenshots',
        'shopee_username',
        'consent_agreed',
        'answers',
        'status',
        'internal_notes',
        'submitted_ip',
        'submitted_at',
        'updated_by',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $submission): void {
            if (blank($submission->reference_code)) {
                $submission->reference_code = self::newReferenceCode();
            }
        });
    }

    /** Nomor Pendaftaran acak, tanpa huruf/angka yang mirip (0/O, 1/I). */
    public static function newReferenceCode(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        do {
            $code = 'AFF-';
            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (static::query()->where('reference_code', $code)->exists());

        return $code;
    }

    protected function casts(): array
    {
        return [
            'age' => 'integer',
            'tiktok_creator_level' => 'integer',
            'tiktok_followers' => 'integer',
            'tiktok_avg_video_views' => 'integer',
            'tiktok_avg_live_views' => 'integer',
            'tiktok_creator_gmv' => 'integer',
            'tiktok_verified_at' => 'datetime',
            'tiktok_screenshots' => 'array',
            'consent_agreed' => 'boolean',
            'answers' => 'array',
            'submitted_at' => 'datetime',
        ];
    }

    public function verifyStatusLabel(): string
    {
        $status = (string) ($this->tiktok_verify_status ?: 'pending');

        return self::VERIFY_STATUSES[$status] ?? 'Menunggu Verifikasi';
    }

    /** @return BelongsTo<AffiliateForm, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(AffiliateForm::class, 'affiliate_form_id');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return HasMany<TikTokAffiliateOrder, $this> */
    public function tiktokAffiliateOrders(): HasMany
    {
        return $this->hasMany(TikTokAffiliateOrder::class, 'affiliate_submission_id');
    }

    /** @return HasMany<AffiliateTrackingLink, $this> */
    public function trackingLinks(): HasMany
    {
        return $this->hasMany(AffiliateTrackingLink::class, 'affiliate_submission_id');
    }

    public function whatsappUrl(): ?string
    {
        $digits = (string) ($this->whatsapp_normalized ?? '');
        if ($digits === '' || strlen($digits) < 9) {
            return null;
        }
        $msg = "Halo Kak {$this->full_name}, terima kasih sudah mendaftar di JUNSO Affiliate Program! Kami dari tim JUNSO ingin mengirimkan bahan konten dan info program reward terbaru.";

        return 'https://wa.me/'.$digits.'?text='.rawurlencode($msg);
    }

    public function tiktokProfileUrl(): ?string
    {
        $raw = trim((string) ($this->tiktok_username ?? ''));
        if ($raw === '' || str_contains(strtolower($raw), 'belum')) {
            return null;
        }
        $handle = ltrim($raw, '@');
        if (preg_match('/^[A-Za-z0-9._]{2,40}$/', $handle) !== 1) {
            return null;
        }

        return 'https://www.tiktok.com/@'.$handle;
    }
}
