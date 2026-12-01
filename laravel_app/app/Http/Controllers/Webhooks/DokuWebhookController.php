<?php

namespace App\Http\Controllers\Webhooks;

use App\Contracts\PaymentGatewayInterface;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Order;
use App\Services\MembershipPaymentService;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Menerima notifikasi/webhook DOKU Checkout (server-to-server) dan menandai
 * pesanan lunas — menggantikan verifikasi manual admin (docs/business-rules.md
 * §5, keputusan klien 01/09/2026). Endpoint publik tanpa sesi/CSRF (dikecualikan
 * di bootstrap/app.php), diamankan Signature (lihat DokuClient) — fail closed:
 * signature tak cocok/hilang → 401. Selalu balas 200 untuk event valid/tak
 * dikenal (order tak ditemukan, status bukan sukses) agar DOKU tidak retry terus
 * (lihat retry-notification.md).
 *
 * Format Request-Target untuk signature notifikasi TERVERIFIKASI 04/09/2026:
 * = path endpoint ini ("/webhooks/doku"), sesuai spek Non-SNAP DOKU
 * ("when DOKU hits merchant endpoints, Request-Target is the path of merchant
 * Notification URL"). Diuji dengan notifikasi bertanda tangan asli ke produksi:
 * lolos verifikasi, balas 200.
 *
 * Semua notifikasi masuk dicatat ke channel log `webhook`
 * (storage/logs/webhook-*.log) TERLEPAS dari LOG_LEVEL — di produksi
 * LOG_LEVEL=error, dan tanpa ini notifikasi yang ditolak signature tidak
 * meninggalkan jejak sama sekali. Insiden 04/09/2026: pembayaran BNI VA
 * MBR-7EDRG2VSME (02/09) tidak pernah masuk, dan tidak ada cara membedakan
 * "ditolak endpoint" dari "tak pernah dikirim DOKU" selain menembak Check
 * Status API. Jangan hapus tanpa pengganti yang setara.
 */
class DokuWebhookController extends Controller
{
    /** Batas potong raw body di log — notifikasi DOKU jauh di bawah ini. */
    private const LOG_BODY_LIMIT = 4000;

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PaymentService $payments,
        private readonly MembershipPaymentService $membershipPayments,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        $headers = $this->flattenHeaders($request);
        $requestPath = '/'.ltrim($request->path(), '/');

        $context = [
            'ip' => $request->ip(),
            'request_target' => $requestPath,
            'client_id' => $headers['client-id'] ?? null,
            'request_id' => $headers['request-id'] ?? null,
            'request_timestamp' => $headers['request-timestamp'] ?? null,
            'signature' => $headers['signature'] ?? null,
            'body' => mb_substr($rawBody, 0, self::LOG_BODY_LIMIT),
        ];

        if (! $this->gateway->verifyNotificationSignature($rawBody, $headers, $requestPath)) {
            // error level: tetap ikut masuk laravel.log produksi (LOG_LEVEL=error)
            // supaya kelihatan tanpa harus membuka file webhook.
            Log::channel('webhook')->error('DOKU notifikasi DITOLAK: signature tidak valid.', $context);
            Log::error('Webhook DOKU ditolak: signature tidak valid.', ['request_id' => $context['request_id']]);

            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $notification = $this->gateway->parseNotification($rawBody);

        Log::channel('webhook')->info('DOKU notifikasi diterima (signature valid).', $context + [
            'invoice' => $notification['invoice_number'],
            'status' => $notification['raw_status'],
        ]);

        if ($notification['invoice_number'] === null) {
            // Event tanpa invoice yang dikenal — balas 200 agar tidak diulang.
            Log::channel('webhook')->warning('DOKU notifikasi tanpa invoice_number — diabaikan.');

            return response()->json(['message' => 'Ignored.']);
        }

        $invoice = $notification['invoice_number'];

        // invoice_number mengidentifikasi Order (order_number, checkout produk)
        // ATAU Membership (invoice_number, iuran Skin Club) — satu endpoint
        // webhook untuk keduanya, dibedakan dari record mana yang cocok.
        $order = Order::where('order_number', $invoice)->first();

        if ($order !== null) {
            $paid = $notification['paid'] && $this->payments->markPaid($order);

            Log::channel('webhook')->info('DOKU notifikasi diproses (order).', [
                'order' => $order->order_number,
                'status' => $notification['raw_status'],
                'order_status_sebelum' => $order->status->value,
                'paid' => $paid,
            ]);

            return response()->json(['message' => 'OK.', 'paid' => $paid]);
        }

        $membership = Membership::where('invoice_number', $invoice)->first();

        if ($membership !== null) {
            $paid = $notification['paid'] && $this->membershipPayments->markPaid($membership);

            Log::channel('webhook')->info('DOKU notifikasi diproses (membership).', [
                'membership' => $membership->invoice_number,
                'status' => $notification['raw_status'],
                'membership_status_sebelum' => $membership->status->value,
                'paid' => $paid,
            ]);

            return response()->json(['message' => 'OK.', 'paid' => $paid]);
        }

        // Invoice tak dikenal: bisa transaksi dari sistem lain di merchant DOKU
        // yang sama, bisa juga tanda invoice_number kita berubah format.
        Log::channel('webhook')->warning('DOKU notifikasi: invoice tidak dikenal.', [
            'invoice' => $invoice,
            'status' => $notification['raw_status'],
        ]);

        return response()->json(['message' => 'Ignored.']);
    }

    /**
     * Nama header dinormalkan ke huruf kecil (Symfony sudah begitu) agar bisa
     * dipakai langsung sebagai kunci konteks log.
     *
     * @return array<string, string>
     */
    private function flattenHeaders(Request $request): array
    {
        $flat = [];

        foreach ($request->headers->all() as $name => $values) {
            $flat[mb_strtolower((string) $name)] = (string) ($values[0] ?? '');
        }

        return $flat;
    }
}
