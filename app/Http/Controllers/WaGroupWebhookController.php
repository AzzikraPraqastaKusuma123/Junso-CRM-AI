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
 * Dilindungi kunci pengaman bersama yang WAJIB diisi, bukan login. CSRF dikecualikan
 * di bootstrap/app.php. Gerbang tidak bisa menambah header, jadi kunci boleh
 * dikirim lewat ?secret= di alamat webhook.
 */
class WaGroupWebhookController extends Controller
{
    public function handle(
        Request $request,
        CrmSettingsService $settings,
        WaGatewayFactory $factory,
        WhatsAppGroupBotService $bot,
    ): JsonResponse {
        $secret = trim((string) $settings->get('wa_group_webhook_secret'));
        if ($secret === '') {
            return response()->json(['ok' => false, 'message' => 'Kunci pengaman webhook belum diisi di CRM.'], 403);
        }
        $given = (string) ($request->header('X-Webhook-Secret') ?? $request->query('secret', ''));
        if (! hash_equals($secret, $given)) {
            return response()->json(['ok' => false, 'message' => 'Secret tidak cocok.'], 401);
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

            $received = $bot->receive($parsed, $factory->activeProvider());
        } catch (Throwable) {
            // Jangan balas error ke gerbang agar tidak memicu pengiriman ulang beruntun.
            return response()->json(['ok' => true, 'handled' => false]);
        }

        if ($received !== null && $received['reply']) {
            // Jawaban AI dibuat setelah gerbang menerima jawaban "ok",
            // supaya gerbang tidak menunggu lama lalu mengirim ulang.
            $task = function () use ($bot, $received): void {
                try {
                    $bot->reply($received['session'], $received['message']);
                } catch (Throwable) {
                    // Gagal menjawab tidak boleh memutus webhook berikutnya.
                }
            };
            app()->runningUnitTests() ? $task() : defer($task);
        }

        return response()->json(['ok' => true, 'duplicate' => $received === null]);
    }
}
