<?php

namespace App\Http\Controllers;

use App\Services\CrmSettingsService;
use App\Services\WaGateway\WaGatewayFactory;
use App\Services\WhatsAppGroupBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Webhook pesan masuk dari gerbang WhatsApp (Fonnte / Wablas) untuk grup komunitas.
 * Dilindungi secret bersama, bukan login. CSRF dikecualikan di bootstrap/app.php.
 */
class WaGroupWebhookController extends Controller
{
    public function handle(
        Request $request,
        CrmSettingsService $settings,
        WaGatewayFactory $factory,
        WhatsAppGroupBotService $bot,
    ): JsonResponse {
        // Validasi secret bersama bila Admin sudah mengaturnya.
        $secret = trim((string) $settings->get('wa_group_webhook_secret'));
        if ($secret !== '') {
            $given = (string) ($request->header('X-Webhook-Secret') ?? $request->query('secret', ''));
            if (! hash_equals($secret, $given)) {
                return response()->json(['ok' => false, 'message' => 'Secret tidak cocok.'], 401);
            }
        }

        // Bot mati: terima tanpa proses agar gerbang tidak mengulang kirim.
        if (! $bot->isEnabled()) {
            return response()->json(['ok' => true, 'skipped' => 'disabled']);
        }

        try {
            $parsed = $factory->parse($request->all());
            if ($parsed === null) {
                return response()->json(['ok' => true, 'skipped' => 'not_group']);
            }

            $bot->processInbound($parsed, $factory->activeProvider());
        } catch (Throwable) {
            // Jangan balas error ke gerbang agar tidak memicu pengiriman ulang beruntun.
            return response()->json(['ok' => true, 'handled' => false]);
        }

        return response()->json(['ok' => true]);
    }
}
