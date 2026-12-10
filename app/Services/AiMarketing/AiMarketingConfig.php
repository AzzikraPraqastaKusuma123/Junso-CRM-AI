<?php

namespace App\Services\AiMarketing;

use App\Models\CrmSetting;

/**
 * Setelan Tim AI Marketing (diatur Administrator) dan profil brand
 * (diisi Owner atau Administrator). Disimpan sebagai JSON di crm_settings.
 */
final class AiMarketingConfig
{
    private const CONFIG_KEY = 'ai_marketing_config';

    private const BRAND_KEY = 'ai_marketing_brand';

    /** @var array<string, mixed> */
    public const DEFAULTS = [
        'max_revisions' => 2,
        'qc_threshold' => 80,
        'daily_jobs_per_user' => 10,
        'cleo_search' => true,
        'models' => ['raka' => '', 'cleo' => '', 'nara' => '', 'tara' => '', 'ari' => ''],
    ];

    /** @var array<string, mixed> */
    public const BRAND_DEFAULTS = [
        'nama_brand' => 'JUNSO',
        'tone' => '',
        'gaya_bahasa' => '',
        'target_audiens' => '',
        'kata_terlarang' => [],
        'catatan' => '',
    ];

    /**
     * @return array{max_revisions: int, qc_threshold: int, daily_jobs_per_user: int, cleo_search: bool, models: array<string, string>}
     */
    public function settings(): array
    {
        $stored = $this->read(self::CONFIG_KEY);
        $models = [];
        foreach (AgentRoster::ORDER as $agent) {
            $models[$agent] = mb_substr(trim((string) ($stored['models'][$agent] ?? '')), 0, 80);
        }

        return [
            'max_revisions' => max(0, min(3, (int) ($stored['max_revisions'] ?? self::DEFAULTS['max_revisions']))),
            'qc_threshold' => max(50, min(95, (int) ($stored['qc_threshold'] ?? self::DEFAULTS['qc_threshold']))),
            'daily_jobs_per_user' => max(1, min(50, (int) ($stored['daily_jobs_per_user'] ?? self::DEFAULTS['daily_jobs_per_user']))),
            'cleo_search' => (bool) ($stored['cleo_search'] ?? self::DEFAULTS['cleo_search']),
            'models' => $models,
        ];
    }

    /** @param  array<string, mixed>  $values */
    public function saveSettings(array $values): void
    {
        $current = $this->settings();
        $next = [
            'max_revisions' => $values['max_revisions'] ?? $current['max_revisions'],
            'qc_threshold' => $values['qc_threshold'] ?? $current['qc_threshold'],
            'daily_jobs_per_user' => $values['daily_jobs_per_user'] ?? $current['daily_jobs_per_user'],
            'cleo_search' => (bool) ($values['cleo_search'] ?? $current['cleo_search']),
            'models' => array_merge($current['models'], array_intersect_key((array) ($values['models'] ?? []), $current['models'])),
        ];

        CrmSetting::set(self::CONFIG_KEY, json_encode($next, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array{nama_brand: string, tone: string, gaya_bahasa: string, target_audiens: string, kata_terlarang: list<string>, catatan: string}
     */
    public function brand(): array
    {
        $stored = $this->read(self::BRAND_KEY);

        return [
            'nama_brand' => trim((string) ($stored['nama_brand'] ?? '')) ?: self::BRAND_DEFAULTS['nama_brand'],
            'tone' => trim((string) ($stored['tone'] ?? '')),
            'gaya_bahasa' => trim((string) ($stored['gaya_bahasa'] ?? '')),
            'target_audiens' => trim((string) ($stored['target_audiens'] ?? '')),
            'kata_terlarang' => self::cleanList($stored['kata_terlarang'] ?? []),
            'catatan' => trim((string) ($stored['catatan'] ?? '')),
        ];
    }

    /** @param  array<string, mixed>  $values */
    public function saveBrand(array $values): void
    {
        $next = [
            'nama_brand' => mb_substr(trim((string) ($values['nama_brand'] ?? '')), 0, 60),
            'tone' => mb_substr(trim((string) ($values['tone'] ?? '')), 0, 500),
            'gaya_bahasa' => mb_substr(trim((string) ($values['gaya_bahasa'] ?? '')), 0, 500),
            'target_audiens' => mb_substr(trim((string) ($values['target_audiens'] ?? '')), 0, 500),
            'kata_terlarang' => array_slice(self::cleanList($values['kata_terlarang'] ?? []), 0, 60),
            'catatan' => mb_substr(trim((string) ($values['catatan'] ?? '')), 0, 1500),
        ];

        CrmSetting::set(self::BRAND_KEY, json_encode($next, JSON_UNESCAPED_UNICODE));
    }

    public function brandFilled(): bool
    {
        $brand = $this->brand();

        return $brand['tone'] !== '' && $brand['target_audiens'] !== '';
    }

    /**
     * Batas panggilan AI satu pekerjaan: Raka 1, Cleo 2, lalu Nara, Tara,
     * dan Ari untuk setiap kesempatan revisi. Bertambah bila manusia meminta revisi.
     */
    public function maxCalls(int $humanRevisions): int
    {
        $perRound = 3 * ($this->settings()['max_revisions'] + 1);

        return 3 + $perRound * (1 + max(0, $humanRevisions));
    }

    /**
     * Pisahkan daftar dari teks per baris atau koma, atau terima array.
     *
     * @return list<string>
     */
    public static function cleanList(mixed $value): array
    {
        $items = is_array($value) ? $value : preg_split('/[\r\n,]+/', (string) $value);

        return array_values(array_unique(array_filter(array_map(
            fn ($v): string => mb_substr(trim((string) $v), 0, 160),
            $items ?: [],
        ), fn (string $v): bool => $v !== '')));
    }

    /** @return array<string, mixed> */
    private function read(string $key): array
    {
        $raw = CrmSetting::get($key);
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? $data : [];
    }
}
