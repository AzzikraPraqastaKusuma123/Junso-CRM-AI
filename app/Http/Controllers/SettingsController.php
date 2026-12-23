<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Services\AccurateApiService;
use App\Services\ApiConnectionMonitorService;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use App\Services\ShopeeContentLiveService;
use App\Services\Social\MetaConnectionService;
use App\Services\Social\ThreadsConnectionService;
use App\Services\TikTokContentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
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
        ThreadsConnectionService $threads,
        AccurateApiService $accurateApi,
    ): Response {
        $display = $settings->forDisplay();
        $tiktokChannel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        $shopeeChannel = Channel::query()->where('code', ChannelCode::Shopee->value)->first();

        return Inertia::render('settings/index', [
            'settings' => $display['settings'],
            'secretsSet' => $display['secrets_set'],
            'assistant' => [
                'avatar_url' => $display['settings']['assistant_avatar_path'] !== '' ? route('assistant.avatar', ['v' => crc32((string) $display['settings']['assistant_avatar_path'])]) : null,
            ],
            'webOverview' => $sync->getWebBridgeOverview(),
            'tiktokContent' => $tiktokContent->status(),
            'metaConnection' => $meta->status(),
            'threadsConnection' => $threads->status(),
            'shopeeVideo' => $shopeeMedia->videoStatus(),
            'shopeeLive' => $shopeeMedia->liveStatus(),
            'accurateApi' => $accurateApi->status(),
            'marketplaceWarehouse' => [
                'tiktok' => [
                    'shop_connected' => $tiktokChannel !== null && (string) $tiktokChannel->access_token !== '' && (string) $tiktokChannel->external_shop_id !== '',
                    'shop_id' => $tiktokChannel?->external_shop_id,
                    'shop_name' => $tiktokChannel?->shop_name ?: $tiktokChannel?->name,
                    'uses_separate_key' => trim((string) ($display['settings']['tiktok_warehouse_app_key'] ?? '')) !== ''
                        || ! empty($display['secrets_set']['tiktok_warehouse_app_secret']),
                    'warehouse_id' => (string) ($display['settings']['tiktok_warehouse_id'] ?? ''),
                ],
                'shopee' => [
                    'shop_connected' => $shopeeChannel !== null && (string) $shopeeChannel->access_token !== '' && (string) $shopeeChannel->external_shop_id !== '',
                    'shop_id' => $shopeeChannel?->external_shop_id,
                    'shop_name' => $shopeeChannel?->shop_name ?: $shopeeChannel?->name,
                    'uses_separate_key' => trim((string) ($display['settings']['shopee_warehouse_partner_id'] ?? '')) !== ''
                        || ! empty($display['secrets_set']['shopee_warehouse_partner_key']),
                    'location_id' => (string) ($display['settings']['shopee_warehouse_location_id'] ?? ''),
                ],
            ],
            'callbackUrls' => [
                'shopee' => url('/channels/shopee/callback'),
                'tiktok' => url('/channels/tiktok/callback'),
                'accurate' => url('/auth/accurate/callback'),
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
            'shopee_warehouse_partner_id' => ['nullable', 'string', 'max:64'],
            'shopee_warehouse_partner_key' => ['nullable', 'string', 'max:255'],
            'shopee_warehouse_location_id' => ['nullable', 'string', 'max:64'],
            'shopee_video_partner_id' => ['nullable', 'string', 'max:64'],
            'shopee_video_partner_key' => ['nullable', 'string', 'max:255'],
            'shopee_live_partner_id' => ['nullable', 'string', 'max:64'],
            'shopee_live_partner_key' => ['nullable', 'string', 'max:255'],
            'tiktok_app_key' => ['nullable', 'string', 'max:100'],
            'tiktok_app_secret' => ['nullable', 'string', 'max:255'],
            'tiktok_env' => ['required', 'in:sandbox,production'],
            'tiktok_service_id' => ['nullable', 'string', 'max:64'],
            'tiktok_warehouse_app_key' => ['nullable', 'string', 'max:100'],
            'tiktok_warehouse_app_secret' => ['nullable', 'string', 'max:255'],
            'tiktok_warehouse_service_id' => ['nullable', 'string', 'max:64'],
            'tiktok_warehouse_id' => ['nullable', 'string', 'max:80'],
            'tiktok_auto_sync_analytics' => ['nullable', 'boolean'],
            'tiktok_content_client_key' => ['nullable', 'string', 'max:100'],
            'tiktok_content_client_secret' => ['nullable', 'string', 'max:255'],
            'tiktok_publish_enabled' => ['nullable', 'boolean'],
            'meta_app_id' => ['nullable', 'string', 'max:64'],
            'meta_app_secret' => ['nullable', 'string', 'max:255'],
            'meta_login_config_id' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]*$/'],
            'meta_ad_account_id' => ['nullable', 'string', 'max:64', 'regex:/^(act_)?[0-9]*$/'],
            'meta_pixel_id' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]*$/'],
            'meta_capi_access_token' => ['nullable', 'string', 'max:500'],
            'meta_capi_test_event_code' => ['nullable', 'string', 'max:64'],
            'meta_capi_enabled' => ['nullable', 'boolean'],
            'threads_app_id' => ['nullable', 'string', 'max:64'],
            'threads_app_secret' => ['nullable', 'string', 'max:255'],
            'alert_telegram_bot_token' => ['nullable', 'string', 'max:255'],
            'alert_telegram_chat_id' => ['nullable', 'string', 'max:64'],
            'alert_email_enabled' => ['nullable', 'boolean'],
            'alert_email_recipients' => ['nullable', 'string', 'max:500'],
            'ai_provider' => ['required', 'in:local,gemini,openai'],
            'ai_api_key' => ['nullable', 'string', 'max:255'],
            'ai_model' => ['nullable', 'string', 'max:100'],
            'ai_daily_token_limit' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'ai_monthly_token_limit' => ['nullable', 'integer', 'min:0', 'max:2000000000'],
            'ai_heavy_model' => ['nullable', 'string', 'max:100'],
            'ai_user_daily_token_limit' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'auto_sync_stock' => ['required', 'boolean'],
            'assistant_name' => ['nullable', 'string', 'max:40'],
            'assistant_briefing_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'wa_group_enabled' => ['nullable', 'boolean'],
            'wa_group_provider' => ['nullable', 'in:fonnte,wablas'],
            'wa_group_token' => ['nullable', 'string', 'max:255'],
            'wa_group_base_url' => ['nullable', 'url', 'max:255'],
            'wa_group_reply_mode' => ['nullable', 'in:mention_or_question,all'],
            'wa_group_trigger_word' => ['nullable', 'string', 'max:40'],
            'wa_group_webhook_secret' => ['nullable', 'string', 'max:255'],
            'tiktok_ads_advertiser_id' => ['nullable', 'string', 'max:80'],
            'tiktok_ads_access_token' => ['nullable', 'string', 'max:500'],
            'accurate_client_id' => ['nullable', 'string', 'max:120'],
            'accurate_client_secret' => ['nullable', 'string', 'max:255'],
            'accurate_host' => ['nullable', 'url', 'max:255'],
            'accurate_db_id' => ['nullable', 'string', 'max:80'],
            'accurate_db_name' => ['nullable', 'string', 'max:120'],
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

        try {
            app(ApiConnectionMonitorService::class)->syncAlerts(notifyUsers: false);
        } catch (\Throwable) {
            // Evaluasi koneksi API tidak boleh menggagalkan penyimpanan setelan.
        }

        // Setelah simpan API key di dashboard, segarkan seluruh kanal yang sudah terhubung di latar belakang tanpa klik manual.
        if (! app()->runningUnitTests()) {
            dispatch(function (): void {
                try {
                    Artisan::call('crm:refresh-marketplace-tokens');
                    Artisan::call('crm:sync-all');
                    Artisan::call('crm:sync-tiktok-content');
                    Artisan::call('crm:sync-shopee-media');
                } catch (\Throwable) {
                    // Jangan gagalkan respons simpan setelan bila ada API eksternal yang belum siap/timeout.
                }
            })->afterResponse();
        }

        return back()->with('success', 'Pengaturan Hub Omnichannel dan AI berhasil disimpan. Kanal yang sudah terhubung disegarkan otomatis di latar belakang.');
    }

    /** Cek koneksi & tarik daftar gudang resmi TikTok Shop (`GET /logistics/202309/warehouses`). */
    public function checkTikTokWarehouses(TikTokShopAdapter $tiktok): JsonResponse
    {
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        if ($channel === null) {
            return response()->json([
                'ok' => false,
                'scope_missing' => false,
                'message' => 'Kanal TikTok Shop belum tersedia di daftar Kanal & Toko.',
                'warehouses' => [],
            ]);
        }

        return response()->json($tiktok->fetchWarehouses($channel));
    }

    /** Cek koneksi & tarik daftar gudang & location_id resmi Shopee (`GET /api/v2/shop/get_warehouse_detail`). */
    public function checkShopeeWarehouses(ShopeeAdapter $shopee): JsonResponse
    {
        $channel = Channel::query()->where('code', ChannelCode::Shopee->value)->first();
        if ($channel === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Kanal Shopee belum tersedia di daftar Kanal & Toko.',
                'warehouses' => [],
            ]);
        }

        return response()->json($shopee->fetchWarehouses($channel));
    }
}
