<?php

namespace App\Services;

use App\Models\CrmSetting;

class CrmSettingsService
{
    /** @var array<string, array{0: string, 1: string}> */
    private const SCHEMA = [
        'junso_web_base_url' => ['services.junso_web.base_url', 'string'],
        'junso_bridge_secret' => ['services.junso_web.secret', 'string'],
        'shopee_partner_id' => ['services.shopee.partner_id', 'string'],
        'shopee_partner_key' => ['services.shopee.partner_key', 'string'],
        'shopee_env' => ['services.shopee.env', 'string'],
        'tiktok_app_key' => ['services.tiktok.app_key', 'string'],
        'tiktok_app_secret' => ['services.tiktok.app_secret', 'string'],
        'tiktok_env' => ['services.tiktok.env', 'string'],
        'ai_provider' => ['services.ai.provider', 'string'], // local | gemini | openai
        'ai_api_key' => ['services.ai.api_key', 'string'],
        'ai_model' => ['services.ai.model', 'string'],
        'auto_sync_stock' => ['services.omnichannel.auto_sync_stock', 'bool'],
    ];

    public function get(string $key): mixed
    {
        if (! isset(self::SCHEMA[$key])) {
            return CrmSetting::get($key);
        }

        [$configPath, $cast] = self::SCHEMA[$key];
        $val = CrmSetting::get($key, config($configPath));

        if ($cast === 'bool') {
            return $val === null ? true : filter_var($val, FILTER_VALIDATE_BOOL);
        }

        return $val === null ? '' : (string) $val;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $out = [];
        foreach (array_keys(self::SCHEMA) as $key) {
            $out[$key] = $this->get($key);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): void
    {
        foreach (self::SCHEMA as $key => [, $cast]) {
            if (! array_key_exists($key, $values)) {
                continue;
            }

            $val = $values[$key];
            if ($cast === 'bool') {
                CrmSetting::set($key, $val ? '1' : '0');
            } else {
                CrmSetting::set($key, $val === null || $val === '' ? null : (string) $val);
            }
        }
    }
}
