<?php

namespace App\Http\Controllers;

use App\Services\CrmSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function index(CrmSettingsService $settings): Response
    {
        return Inertia::render('settings/index', [
            'settings' => $settings->all(),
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
            'ai_provider' => ['required', 'in:local,gemini,openai'],
            'ai_api_key' => ['nullable', 'string', 'max:255'],
            'ai_model' => ['nullable', 'string', 'max:100'],
            'auto_sync_stock' => ['required', 'boolean'],
        ]);

        $settings->update($validated);

        return back()->with('success', 'Pengaturan Hub Omnichannel & AI berhasil disimpan.');
    }
}
