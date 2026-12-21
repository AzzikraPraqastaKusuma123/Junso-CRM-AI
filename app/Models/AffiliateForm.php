<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AffiliateForm extends Model
{
    use RecordsHistory;

    protected $fillable = [
        'slug',
        'title',
        'description',
        'thank_you_message',
        'is_active',
        'require_access_code',
        'access_code',
        'fields',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'require_access_code' => 'boolean',
            'fields' => 'array',
        ];
    }

    /** @return HasMany<AffiliateSubmission, $this> */
    public function submissions(): HasMany
    {
        return $this->hasMany(AffiliateSubmission::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function publicUrl(): string
    {
        $customHost = trim((string) config('services.public_forms.host', ''));
        if ($customHost !== '') {
            $base = str_starts_with($customHost, 'http://') || str_starts_with($customHost, 'https://')
                ? rtrim($customHost, '/')
                : 'https://'.rtrim($customHost, '/');

            return $base.'/f/'.$this->slug;
        }

        if (! app()->runningInConsole() && app()->bound('request')) {
            $req = request();
            $forwardedHost = trim((string) $req->headers->get('X-Forwarded-Host', ''));
            $host = $forwardedHost !== '' ? explode(',', $forwardedHost)[0] : $req->getHttpHost();
            $isHttps = $req->isSecure()
                || strtolower((string) $req->headers->get('X-Forwarded-Proto')) === 'https';
            $scheme = $isHttps ? 'https' : $req->getScheme();

            if ($host !== '') {
                return "{$scheme}://".trim($host).'/f/'.$this->slug;
            }
        }

        return url('/f/'.$this->slug);
    }
}
