<?php

namespace App\Http\Controllers;

use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function index(CrmSettingsService $settings, OmnichannelSyncService $sync): Response
    {
        $display = $settings->forDisplay();

        return Inertia::render('settings/index', [
            'settings' => $display['settings'],
            'secretsSet' => $display['secrets_set'],
            'webOverview' => $sync->getWebBridgeOverview(),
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
            'tiktok_app_key' => ['nullable', 'string', 'max:100'],
            'tiktok_app_secret' => ['nullable', 'string', 'max:255'],
            'tiktok_env' => ['required', 'in:sandbox,production'],
            'tiktok_service_id' => ['nullable', 'string', 'max:64'],
            'ai_provider' => ['required', 'in:local,gemini,openai'],
            'ai_api_key' => ['nullable', 'string', 'max:255'],
            'ai_model' => ['nullable', 'string', 'max:100'],
            'auto_sync_stock' => ['required', 'boolean'],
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

        $settings->update($validated);

        return back()->with('success', 'Pengaturan Hub Omnichannel & AI berhasil disimpan.');
    }
}
