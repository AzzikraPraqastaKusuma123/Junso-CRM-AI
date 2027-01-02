<?php

namespace App\Http\Controllers;

use App\Services\CrmSettingsService;
use App\Services\WaGateway\WaGatewayFactory;
use App\Services\WaGroupSetupService;
use App\Services\WhatsAppGroupBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Webhook pesan masuk dari gerbang WhatsApp (Fonnte / Wablas) untuk grup komunitas.
 * Dilindungi kunci pengaman bersama yang WAJIB diisi, bukan login. CSRF dikecualikan
 * di bootstrap/app.php. Fonnte dan Wablas tidak bisa menambah header, jadi kunci boleh
 * dikirim lewat ?secret= di alamat webhook. Header X-Webhook-Secret tetap diutamakan.
 * Kunci wajib minimal 24 huruf saat disimpan, dan alamat yang salah kunci berulang kali dikunci sementara.
 */
class WaGroupWebhookController extends Controller
{
    public function handle(
        Request $request,
        CrmSettingsService $settings,
        WaGatewayFactory $factory,
        WhatsAppGroupBotService $bot,
        WaGroupSetupService $setup,
    ): JsonResponse {
        // Catatan pesan terakhir dari gerbang untuk langkah sambung: hanya nama data, tanpa isi pesan.
        $payload = $request->all();
        $provider = $factory->activeProvider();

        $secret = trim((string) $settings->get('wa_group_webhook_secret'));
        if ($secret === '') {
            $setup->recordWebhook('secret_missing', $payload, $provider);

            return response()->json(['ok' => false, 'message' => 'Kunci pengaman webhook belum diisi di CRM.'], 403);
        }
        // Penebak kunci dihentikan: 20 kali salah dari satu alamat internet dikunci 15 menit.
        $guessKey = 'wa-webhook-wrong:'.sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($guessKey, 20)) {
            $setup->recordWebhook('secret_wrong', $payload, $provider);

            return response()->json(['ok' => false, 'message' => 'Terlalu banyak kunci salah. Coba lagi nanti.'], 429);
        }
        $given = (string) ($request->header('X-Webhook-Secret') ?? $request->query('secret', ''));
        if (! hash_equals($secret, $given)) {
            RateLimiter::hit($guessKey, 900);
            $setup->recordWebhook('secret_wrong', $payload, $provider);

            return response()->json(['ok' => false, 'message' => 'Secret tidak cocok.'], 401);
        }

        // Bot mati: terima tanpa proses agar gerbang tidak mengulang kirim.
        if (! $bot->isEnabled()) {
            $setup->recordWebhook('disabled', $payload, $provider);

            return response()->json(['ok' => true, 'skipped' => 'disabled']);
        }

        try {
            $parsed = $factory->parse($payload);
            if ($parsed === null) {
                // Chat pribadi ke nomor bot: hanya kata CEK untuk status pesanan yang dijawab.
                $private = $factory->parsePrivate($payload);
                $status = $private !== null ? $bot->handlePrivate($private) : 'ignored';
                $setup->recordWebhook($status === 'ignored' ? 'not_group' : 'private_check', $payload, $provider);

                return response()->json(['ok' => true, 'skipped' => 'not_group', 'private' => $status]);
            }

            $received = $bot->receive($parsed, $provider);
            $setup->recordWebhook($received === null ? 'duplicate' : 'received', $payload, $provider);
        } catch (Throwable) {
            $setup->recordWebhook('error', $payload, $provider);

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
