<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderManagementService;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Menerima callback/webhook status pengiriman dari agregator Biteship dan
 * memperbarui status pengiriman pesanan (otomatis menyelesaikan pesanan saat
 * kurir melaporkan "delivered"). Endpoint publik tanpa sesi/CSRF, jadi diamankan
 * dengan token rahasia (services.biteship.webhook_token) yang dicocokkan via
 * hash_equals. Selalu membalas 200 untuk event yang tak relevan agar Biteship
 * tidak mengulang kirim; hanya token salah yang dibalas 401.
 *
 * @see https://biteship.com/id/docs/api/webhooks
 */
class BiteshipWebhookController extends Controller
{
    public function __construct(
        private readonly OrderManagementService $orders,
        private readonly SettingsService $settings,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (! $this->tokenValid($request)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $status = $this->extractStatus($request);
        $order = $this->resolveOrder($request);

        if ($order === null || $status === '') {
            // Event tanpa pesanan/status yang dikenal (mis. ping atau order lain).
            // Balas 200 agar Biteship tidak terus mengulang.
            return response()->json(['message' => 'Ignored.']);
        }

        $completed = $this->orders->applyShippingStatus($order, $status);

        Log::info('Webhook Biteship diterima', [
            'order' => $order->order_number,
            'status' => $status,
            'completed' => $completed,
        ]);

        return response()->json([
            'message' => 'OK.',
            'completed' => $completed,
        ]);
    }

    /**
     * Cocokkan token dari header X-Callback-Token atau query ?token= dengan
     * token terkonfigurasi (hash_equals, tahan timing attack). Token diatur dari
     * Pengaturan admin (fallback .env). Fail closed: bila token belum
     * dikonfigurasi, tolak semua request.
     */
    private function tokenValid(Request $request): bool
    {
        $expected = $this->settings->get('biteship_webhook_token');

        if (! is_string($expected) || $expected === '') {
            return false;
        }

        $tokenQuery = $request->query('token');

        $provided = $request->header('X-Callback-Token')
            ?? $request->header('X-Webhook-Token')
            ?? (is_string($tokenQuery) ? $tokenQuery : '');

        return hash_equals($expected, $provided);
    }

    /**
     * Status kurir dari beberapa kemungkinan lokasi field pada payload Biteship.
     */
    private function extractStatus(Request $request): string
    {
        $status = $request->input('status')
            ?? $request->input('courier_status')
            ?? $request->input('courier.status')
            ?? '';

        return is_string($status) ? trim($status) : '';
    }

    /**
     * Cari pesanan dari pengenal yang dikirim Biteship: reference_id (=
     * order_number yang kita set saat buat resi), lalu id tracking kurir, lalu
     * nomor resi (waybill). Defensif terhadap variasi nama field.
     */
    private function resolveOrder(Request $request): ?Order
    {
        $reference = $this->firstString($request, ['reference_id', 'order_reference_id']);

        if ($reference !== null) {
            $order = Order::where('order_number', $reference)->first();

            if ($order !== null) {
                return $order;
            }

            // Reference bisa bersufiks retry "-R<timestamp>" (dipakai BiteshipClient
            // saat reference asli sudah "terbakar" di Biteship) — lucuti dulu.
            $stripped = preg_replace('/-R\d+$/', '', $reference);

            if ($stripped !== null && $stripped !== $reference) {
                $order = Order::where('order_number', $stripped)->first();

                if ($order !== null) {
                    return $order;
                }
            }
        }

        $trackingId = $this->firstString($request, ['courier_tracking_id', 'courier.tracking_id', 'tracking_id']);

        if ($trackingId !== null) {
            $order = Order::where('shipping_tracking_id', $trackingId)->first();

            if ($order !== null) {
                return $order;
            }
        }

        $waybill = $this->firstString($request, ['courier_waybill_id', 'courier.waybill_id', 'waybill_id']);

        if ($waybill !== null) {
            return Order::where('airwaybill_number', $waybill)->first();
        }

        return null;
    }

    /**
     * Nilai string non-kosong pertama dari daftar key input (mendukung dot-notation).
     *
     * @param  array<int, string>  $keys
     */
    private function firstString(Request $request, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $request->input($key);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
