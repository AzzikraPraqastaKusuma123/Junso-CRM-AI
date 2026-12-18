<?php

namespace App\Http\Controllers;

use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use App\Services\ShopeeContentLiveService;
use App\Services\Social\MetaConnectionService;
use App\Services\TikTokContentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function index(
        CrmSettingsService $settings,
        OmnichannelSyncService $sync,
        TikTokContentService $tiktokContent,
        ShopeeContentLiveService $shopeeMedia,
        MetaConnectionService $meta,
    ): Response {
        $display = $settings->forDisplay();

        return Inertia::render('settings/index', [
            'settings' => $display['settings'],
            'secretsSet' => $display['secrets_set'],
            'assistant' => [
                'avatar_url' => $display['settings']['assistant_avatar_path'] !== '' ? route('assistant.avatar', ['v' => crc32((string) $display['settings']['assistant_avatar_path'])]) : null,
            ],
            'webOverview' => $sync->getWebBridgeOverview(),
            'tiktokContent' => $tiktokContent->status(),
            'metaConnection' => $meta->status(),
            'shopeeVideo' => $shopeeMedia->videoStatus(),
            'shopeeLive' => $shopeeMedia->liveStatus(),
            'callbackUrls' => [
                'shopee' => url('/channels/shopee/callback'),
                'tiktok' => url('/channels/tiktok/callback'),
            ],
            'webhookUrls' => [
                'junso' => url('/webhooks/junso'),
                'shopee' => url('/webhooks/shopee'),
                'tiktok' => url('/webhooks/tiktok'),
            ],
        ]);
    }

    public function update(Request $request, CrmSettingsService $settings): RedirectResponse
    {
        $validated = $request->validate([
            'junso_web_base_url' => ['nullable', 'url', 'max:255'],
            'junso_bridge_secret' => ['nullable', 'string', 'max:255'],
            'shopee_partner_id' => ['nullable', 'string', 'max:64'],
            'shopee_partner_key' => ['nullable', 'string', 'max:255'],
            'shopee_env' => ['required', 'in:sandbox,production'],
            'shopee_video_partner_id' => ['nullable', 'string', 'max:64'],
            'shopee_video_partner_key' => ['nullable', 'string', 'max:255'],
            'shopee_live_partner_id' => ['nullable', 'string', 'max:64'],
            'shopee_live_partner_key' => ['nullable', 'string', 'max:255'],
            'tiktok_app_key' => ['nullable', 'string', 'max:100'],
            'tiktok_app_secret' => ['nullable', 'string', 'max:255'],
            'tiktok_env' => ['required', 'in:sandbox,production'],
            'tiktok_service_id' => ['nullable', 'string', 'max:64'],
            'tiktok_auto_sync_analytics' => ['nullable', 'boolean'],
            'tiktok_content_client_key' => ['nullable', 'string', 'max:100'],
            'tiktok_content_client_secret' => ['nullable', 'string', 'max:255'],
            'tiktok_publish_enabled' => ['nullable', 'boolean'],
            'meta_app_id' => ['nullable', 'string', 'max:64'],
            'meta_app_secret' => ['nullable', 'string', 'max:255'],
            'meta_login_config_id' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]*$/'],
            'alert_telegram_bot_token' => ['nullable', 'string', 'max:255'],
            'alert_telegram_chat_id' => ['nullable', 'string', 'max:64'],
            'alert_email_enabled' => ['nullable', 'boolean'],
            'alert_email_recipients' => ['nullable', 'string', 'max:500'],
            'ai_provider' => ['required', 'in:local,gemini,openai'],
            'ai_api_key' => ['nullable', 'string', 'max:255'],
            'ai_model' => ['nullable', 'string', 'max:100'],
            'ai_daily_token_limit' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'ai_monthly_token_limit' => ['nullable', 'integer', 'min:0', 'max:2000000000'],
            'auto_sync_stock' => ['required', 'boolean'],
            'assistant_name' => ['nullable', 'string', 'max:40'],
            'assistant_briefing_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'clear_secrets' => ['nullable', 'array'],
            'clear_secrets.*' => ['string', 'in:'.implode(',', CrmSettingsService::SECRET_KEYS)],
        ]);

        // Secret tidak pernah dikirim ke browser: field kosong = pertahankan nilai lama,
        // kecuali admin secara eksplisit memilih menghapusnya (clear_secrets).
        $toClear = $validated['clear_secrets'] ?? [];
        unset($validated['clear_secrets']);

        foreach (CrmSettingsService::SECRET_KEYS as $key) {
            if (in_array($key, $toClear, true)) {
                $validated[$key] = null;
            } elseif (($validated[$key] ?? '') === '' || ($validated[$key] ?? null) === null) {
                unset($validated[$key]);
            }
        }

        unset($validated['assistant_avatar_path']);
        $validated['shopee_env'] = 'production';
        $validated['tiktok_env'] = 'production';
        $settings->update($validated);

        return back()->with('success', 'Pengaturan Hub Omnichannel dan AI berhasil disimpan.');
    }
}
