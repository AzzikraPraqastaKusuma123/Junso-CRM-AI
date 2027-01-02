<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\CrmSetting;
use App\Services\AccurateApiService;
use App\Services\ApiConnectionMonitorService;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use App\Services\ShopeeContentLiveService;
use App\Services\Social\MetaConnectionService;
use App\Services\Social\SocialPublishService;
use App\Services\Social\ThreadsConnectionService;
use App\Services\TikTokContentService;
use App\Support\RuntimeSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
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

        $assistantAvatar = (string) ($display['settings']['assistant_avatar_path'] ?? '');

        return Inertia::render('settings/index', [
            'settings' => $display['settings'],
            'secretsSet' => $display['secrets_set'],
            'assistant' => [
                'avatar_url' => $assistantAvatar !== '' && Storage::disk('local')->exists($assistantAvatar)
                    ? route('assistant.avatar', ['v' => crc32($assistantAvatar)])
                    : null,
            ],
            'webOverview' => $sync->getWebBridgeOverview(),
            'tiktokContent' => $tiktokContent->status(),
            'metaConnection' => $meta->status(),
            'threadsConnection' => $threads->status(),
            'shopeeVideo' => $shopeeMedia->videoStatus(),
            'shopeeLive' => $shopeeMedia->liveStatus(),
            'accurateApi' => $accurateApi->status(),
            'platformHealth' => $this->platformHealth(),
            'socialPublish' => [
                'active' => SocialPublishService::enabledHere(),
                'from_env' => (bool) config('services.social_publish.enabled_from_env'),
                'production' => app()->isProduction(),
                'app_host' => RuntimeSettings::appHost(),
                'locked_host' => (string) (CrmSetting::get(RuntimeSettings::PUBLISH_HOST) ?? ''),
            ],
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
            'youtube_api_key' => ['nullable', 'string', 'max:255'],
            'auto_sync_stock' => ['required', 'boolean'],
            'assistant_name' => ['nullable', 'string', 'max:40'],
            'assistant_briefing_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'wa_group_enabled' => ['nullable', 'boolean'],
            'wa_group_provider' => ['nullable', 'in:fonnte,wablas'],
            'wa_group_token' => ['nullable', 'string', 'max:255'],
            'wa_group_base_url' => ['nullable', 'url', 'max:255'],
            'wa_group_reply_mode' => ['nullable', 'in:mention_or_question,all'],
            'wa_group_trigger_word' => ['nullable', 'string', 'max:40'],
            'wa_group_webhook_secret' => ['nullable', 'string', 'min:24', 'max:255'],
            'tiktok_ads_advertiser_id' => ['nullable', 'string', 'max:80'],
            'tiktok_ads_access_token' => ['nullable', 'string', 'max:500'],
            'accurate_client_id' => ['nullable', 'string', 'max:120'],
            'accurate_client_secret' => ['nullable', 'string', 'max:255'],
            'accurate_host' => ['nullable', 'url', 'max:255'],
            'accurate_db_id' => ['nullable', 'string', 'max:80'],
            'accurate_db_name' => ['nullable', 'string', 'max:120'],
            'social_publish_enabled' => ['nullable', 'boolean'],
            'public_form_host' => ['nullable', 'string', 'max:190', 'regex:/^(https?:\/\/)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\/?$/i'],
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

        $this->guardPublicFormHost($request, $validated);
        $publishHost = $this->guardSocialPublish($settings, $validated);

        // Cegah salah tempel Client Secret (32 karakter huruf besar-kecil) ke kolom Client Key TikTok.
        $incomingTkKey = array_key_exists('tiktok_content_client_key', $validated)
            ? trim((string) ($validated['tiktok_content_client_key'] ?? ''))
            : null;
        if ($incomingTkKey !== null && $incomingTkKey !== '') {
            $incomingTkSecret = array_key_exists('tiktok_content_client_secret', $validated)
                ? (string) ($validated['tiktok_content_client_secret'] ?? '')
                : (string) $settings->get('tiktok_content_client_secret');
            $diag = app(TikTokContentService::class)->keyDiagnostic($incomingTkKey, $incomingTkSecret);
            if (! $diag['valid']) {
                return back()->withErrors([
                    'tiktok_content_client_key' => $diag['warning'] ?? 'Format Client Key TikTok tidak valid.',
                ]);
            }
        }

        $tkCredentialsChanged = ($incomingTkKey !== null && $incomingTkKey !== trim((string) $settings->get('tiktok_content_client_key')))
            || array_key_exists('tiktok_content_client_secret', $validated);

        $request->attributes->set('activity_message', $this->describeChanges($settings, $validated, $toClear));
        $settings->update($validated);
        if ($tkCredentialsChanged) {
            app(TikTokContentService::class)->resetReconnectFlag();
        }
        if ($publishHost !== false) {
            CrmSetting::set(RuntimeSettings::PUBLISH_HOST, $publishHost);
        }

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

    /**
     * Domain formulir affiliate disimpan tanpa http dan garis miring. Alamat CRM sendiri ditolak,
     * karena di domain formulir semua halaman selain formulir ditutup 404, termasuk halaman ini.
     *
     * @param  array<string, mixed>  $validated
     */
    private function guardPublicFormHost(Request $request, array &$validated): void
    {
        if (! array_key_exists('public_form_host', $validated)) {
            return;
        }

        $host = RuntimeSettings::normalizeHost((string) ($validated['public_form_host'] ?? ''));
        if ($host !== '' && RuntimeSettings::isOwnHost($host, $request->getHost())) {
            throw ValidationException::withMessages([
                'public_form_host' => 'Domain formulir tidak boleh sama dengan alamat CRM. Pakai domain lain, misalnya form.junso.id.',
            ]);
        }

        $validated['public_form_host'] = $host === '' ? null : $host;
    }

    /**
     * Sakelar posting otomatis hanya bisa dinyalakan di server hosting, lalu dikunci ke alamat server itu.
     * Salinan database di laptop tidak ikut memposting walau sakelarnya tercatat menyala.
     *
     * @param  array<string, mixed>  $validated
     * @return string|null|false alamat server untuk dikunci, null untuk melepas kunci, false bila tidak berubah
     */
    private function guardSocialPublish(CrmSettingsService $settings, array $validated): string|null|false
    {
        if (! array_key_exists('social_publish_enabled', $validated)) {
            return false;
        }

        $before = (bool) $settings->get('social_publish_enabled');
        $after = (bool) $validated['social_publish_enabled'];

        if (! $after) {
            return null;
        }

        $host = RuntimeSettings::appHost();
        if (! app()->isProduction() || $host === '') {
            if (! $before) {
                throw ValidationException::withMessages([
                    'social_publish_enabled' => 'Posting otomatis hanya bisa dinyalakan di server hosting, supaya CRM di laptop tidak ikut memposting.',
                ]);
            }

            return false;
        }

        return $host;
    }

    /**
     * Catatan Riwayat Aktivitas: nama pengaturan yang berubah saja, tanpa nilainya.
     *
     * @param  array<string, mixed>  $validated
     * @param  list<string>  $cleared
     */
    private function describeChanges(CrmSettingsService $settings, array $validated, array $cleared): string
    {
        $before = $settings->all();
        $names = [];

        foreach ($validated as $key => $value) {
            if (! array_key_exists($key, $before)) {
                continue;
            }

            if (in_array($key, CrmSettingsService::SECRET_KEYS, true)) {
                $names[] = $key.(in_array($key, $cleared, true) ? ' dihapus' : ' diganti');

                continue;
            }

            $old = is_bool($before[$key]) ? ($before[$key] ? '1' : '0') : trim((string) $before[$key]);
            $new = is_bool($value) ? ($value ? '1' : '0') : trim((string) ($value ?? ''));
            if (is_bool($before[$key])) {
                $new = filter_var($value, FILTER_VALIDATE_BOOL) ? '1' : '0';
            }

            if ($old !== $new) {
                $names[] = $key;
            }
        }

        if ($names === []) {
            return 'Menyimpan Setelan API tanpa perubahan.';
        }

        $shown = array_slice($names, 0, 12);
        $rest = count($names) - count($shown);

        return 'Memperbarui Setelan API: '.implode(', ', $shown).($rest > 0 ? " dan {$rest} lainnya" : '').'.';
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

    /** Cek daftar webhook TikTok Shop yang saat ini terdaftar di TikTok (`GET /event/202309/webhooks`). */
    public function checkTikTokWebhooks(TikTokShopAdapter $tiktok): JsonResponse
    {
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        $targetUrl = url('/webhooks/tiktok');
        $isHttpsPublic = $this->isPublicHttpsUrl($targetUrl);

        if ($channel === null || (string) $channel->access_token === '' || (string) $channel->external_shop_id === '') {
            return response()->json([
                'ok' => false,
                'message' => 'TikTok Shop belum terhubung. Sambungkan akun toko terlebih dahulu di menu Toko Online.',
                'webhook_url' => $targetUrl,
                'is_https_public' => $isHttpsPublic,
                'expected_topics' => TikTokShopAdapter::WEBHOOK_EVENT_TYPES,
                'registered_count' => 0,
                'missing' => TikTokShopAdapter::WEBHOOK_EVENT_TYPES,
                'webhooks' => [],
                'cs_scope_granted' => false,
            ]);
        }

        $list = $tiktok->listWebhooks($channel);
        $grantedScopes = array_map('strval', (array) ($channel->credentials['granted_scopes'] ?? []));
        $csScopeGranted = in_array('seller.customer_service', $grantedScopes, true);

        if (! $list['ok']) {
            return response()->json([
                'ok' => false,
                'message' => (string) ($list['message'] ?? 'Gagal membaca daftar webhook dari TikTok Shop.'),
                'webhook_url' => $targetUrl,
                'is_https_public' => $isHttpsPublic,
                'expected_topics' => TikTokShopAdapter::WEBHOOK_EVENT_TYPES,
                'registered_count' => 0,
                'missing' => TikTokShopAdapter::WEBHOOK_EVENT_TYPES,
                'webhooks' => [],
                'cs_scope_granted' => $csScopeGranted,
            ]);
        }

        $webhooks = (array) ($list['webhooks'] ?? []);
        $registeredMap = [];
        foreach ($webhooks as $hook) {
            $type = (string) ($hook['event_type'] ?? '');
            if ($type !== '') {
                $registeredMap[$type] = (string) ($hook['address'] ?? '');
            }
        }

        $expected = TikTokShopAdapter::WEBHOOK_EVENT_TYPES;
        $missing = array_values(array_diff($expected, array_keys($registeredMap)));
        $registeredCount = count($expected) - count($missing);

        $message = $missing === []
            ? "Semua {$registeredCount}/".count($expected).' webhook utama TikTok Shop sudah terdaftar aktif.'
            : "{$registeredCount}/".count($expected).' webhook utama terdaftar. Masih ada '.count($missing).' topik yang belum didaftarkan.';

        return response()->json([
            'ok' => true,
            'message' => $message,
            'webhook_url' => $targetUrl,
            'is_https_public' => $isHttpsPublic,
            'expected_topics' => $expected,
            'registered_count' => $registeredCount,
            'missing' => $missing,
            'webhooks' => $webhooks,
            'cs_scope_granted' => $csScopeGranted,
            'cs_webhook_registered' => array_key_exists('NEW_MESSAGE', $registeredMap),
        ]);
    }

    /** Daftarkan seluruh 10 webhook utama TikTok Shop (plus NEW_MESSAGE bila scope CS aktif) langsung dari UI Admin. */
    public function registerTikTokWebhooks(Request $request, TikTokShopAdapter $tiktok): JsonResponse
    {
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        $targetUrl = url('/webhooks/tiktok');
        $isHttpsPublic = $this->isPublicHttpsUrl($targetUrl);

        if ($channel === null || (string) $channel->access_token === '' || (string) $channel->external_shop_id === '') {
            return response()->json([
                'ok' => false,
                'message' => 'TikTok Shop belum terhubung. Sambungkan akun toko terlebih dahulu di menu Toko Online.',
                'webhook_url' => $targetUrl,
                'is_https_public' => $isHttpsPublic,
                'expected_topics' => TikTokShopAdapter::WEBHOOK_EVENT_TYPES,
                'registered_count' => 0,
                'missing' => TikTokShopAdapter::WEBHOOK_EVENT_TYPES,
                'webhooks' => [],
            ], 422);
        }

        if (! $isHttpsPublic) {
            return response()->json([
                'ok' => false,
                'message' => "Alamat webhook ({$targetUrl}) harus HTTPS publik di domain hosting (misalnya https://crm.junso.id/webhooks/tiktok). Klik tombol ini setelah CRM dibuka di domain produksi.",
                'webhook_url' => $targetUrl,
                'is_https_public' => false,
                'expected_topics' => TikTokShopAdapter::WEBHOOK_EVENT_TYPES,
                'registered_count' => 0,
                'missing' => TikTokShopAdapter::WEBHOOK_EVENT_TYPES,
                'webhooks' => [],
            ], 422);
        }

        $grantedScopes = array_map('strval', (array) ($channel->credentials['granted_scopes'] ?? []));
        $csScopeGranted = in_array('seller.customer_service', $grantedScopes, true);

        $results = [];
        $okCount = 0;
        $failedTopics = [];

        foreach (TikTokShopAdapter::WEBHOOK_EVENT_TYPES as $eventType) {
            $res = $tiktok->registerWebhook($channel, $eventType, $targetUrl);
            $results[] = [
                'event_type' => $eventType,
                'ok' => (bool) ($res['ok'] ?? false),
                'message' => (string) ($res['message'] ?? ''),
            ];
            if (! empty($res['ok'])) {
                $okCount++;
            } else {
                $failedTopics[] = $eventType;
            }
        }

        $csWebhookRegistered = false;
        if ($csScopeGranted) {
            $csRes = $tiktok->registerWebhook($channel, 'NEW_MESSAGE', $targetUrl);
            $csWebhookRegistered = ! empty($csRes['ok']);
            $results[] = [
                'event_type' => 'NEW_MESSAGE',
                'ok' => $csWebhookRegistered,
                'message' => (string) ($csRes['message'] ?? ''),
            ];
        }

        $list = $tiktok->listWebhooks($channel);
        $webhooks = (array) ($list['webhooks'] ?? []);
        $registeredTypes = array_values(array_filter(array_map(
            static fn ($h): string => is_array($h) ? (string) ($h['event_type'] ?? '') : '',
            $webhooks,
        )));
        $missing = array_values(array_diff(TikTokShopAdapter::WEBHOOK_EVENT_TYPES, $registeredTypes));

        $request->attributes->set(
            'activity_message',
            "Mendaftarkan {$okCount}/".count(TikTokShopAdapter::WEBHOOK_EVENT_TYPES)." webhook TikTok Shop ke {$targetUrl}.",
        );

        $allOk = $failedTopics === [];
        $message = $allOk
            ? "Berhasil mendaftarkan semua {$okCount}/".count(TikTokShopAdapter::WEBHOOK_EVENT_TYPES)." webhook TikTok Shop ke {$targetUrl}."
            : "Terdaftar {$okCount}/".count(TikTokShopAdapter::WEBHOOK_EVENT_TYPES).' webhook. Gagal pada: '.implode(', ', $failedTopics).'.';

        return response()->json([
            'ok' => $allOk,
            'message' => $message,
            'webhook_url' => $targetUrl,
            'is_https_public' => true,
            'expected_topics' => TikTokShopAdapter::WEBHOOK_EVENT_TYPES,
            'registered_count' => count(TikTokShopAdapter::WEBHOOK_EVENT_TYPES) - count($missing),
            'missing' => $missing,
            'webhooks' => $webhooks,
            'results' => $results,
            'cs_scope_granted' => $csScopeGranted,
            'cs_webhook_registered' => $csWebhookRegistered || in_array('NEW_MESSAGE', $registeredTypes, true),
        ]);
    }

    /**
     * Masalah sambungan per jalur dari Monitor Koneksi API, supaya kartu Panduan Hubungkan
     * Platform tidak menandai Aktif saat token kedaluwarsa atau sinkron terus gagal.
     *
     * @return array<string, string>
     */
    private function platformHealth(): array
    {
        try {
            $snapshot = app(ApiConnectionMonitorService::class)->snapshot();
        } catch (\Throwable) {
            return [];
        }

        $problems = [];
        foreach ($snapshot['items'] as $item) {
            if (in_array($item['status'], ['connected', 'not_configured', 'needs_oauth'], true)) {
                continue;
            }
            $key = $item['key'] === 'shopee_shop' ? 'shopee' : $item['key'];
            $problems[$key] = mb_substr($item['status_label'].'. '.$item['detail'], 0, 300);
        }

        return $problems;
    }

    private function isPublicHttpsUrl(string $url): bool
    {
        if (! str_starts_with(strtolower($url), 'https://')) {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return false;
        }

        return ! str_ends_with($host, '.local') && ! str_ends_with($host, '.test');
    }
}
