<?php

namespace App\Services\Payment;

use App\Contracts\Payable;
use App\Contracts\PaymentGatewayInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Klien HTTP DOKU Checkout (halaman pembayaran hosted) di belakang
 * {@see PaymentGatewayInterface} — keputusan klien 01/09/2026: pembayaran
 * otomatis menggantikan transfer manual (docs/business-rules.md §5).
 *
 * Endpoint & signature dicocokkan ke dokumentasi resmi DOKU
 * (developers.doku.com, dicek 01/09/2026):
 * - `POST {base}/checkout/v1/payment` — bikin sesi pembayaran. Respons sukses
 *   berisi `response.payment.url` (halaman hosted), `response.payment.token_id`,
 *   dan `response.payment.expired_date` (format `YmdHis`).
 * - Signature (Non-SNAP), dipakai SAMA PERSIS untuk request keluar maupun
 *   verifikasi notifikasi/webhook masuk:
 *   `Digest = base64(sha256(raw JSON body))`
 *   `component = "Client-Id:{id}\nRequest-Id:{id}\nRequest-Timestamp:{ts}\nRequest-Target:{path}\nDigest:{digest}"`
 *   `Signature = "HMACSHA256=" + base64(hmac_sha256(component, secretKey))`
 *
 * `payment.payment_due_date` satuannya **MENIT**, default DOKU 60 (dipastikan
 * 04/09/2026 dari koleksi Postman resmi mereka + pengamatan: sesi yang dibuat
 * tanpa field ini mati tepat 60 menit). Sebelumnya field ini tidak dikirim
 * karena satuannya tak jelas di dokumentasi, akibatnya sesi mati dalam 1 jam
 * padahal toko menjanjikan 24 jam (Pengaturan `payment_deadline_hours`) —
 * pelanggan yang menyimpan nomor VA untuk dibayar nanti menemukannya sudah
 * mati. Sekarang diisi dari {@see Payable::paymentDueMinutes()}.
 *
 * `expired_date` pada respons DOKU dikirim dalam **WIB**, bukan UTC. Sempat
 * di-parse tanpa zona waktu (04/09/2026) sehingga `payment_url_expires_at`
 * tersimpan 7 jam lebih lama dari kenyataan, dan `checkoutUrlFor()` memakai
 * ulang link yang sudah mati alih-alih membuat sesi baru.
 *
 * `payment.payment_method_types` SENGAJA selalu dikirim kosong (dites empiris
 * ke production 02/09/2026, diterima DOKU) — biarkan DOKU otomatis tampilkan
 * kanal yang aktif di akun merchant, bukan daftar manual admin. Sebelumnya
 * admin harus isi kode kanal satu-satu di Pengaturan (rawan salah: satu kode
 * kanal yang belum aktif di dashboard DOKU bikin SELURUH request gagal, bukan
 * cuma kanal itu yang di-skip) — dihapus demi kesederhanaan.
 *
 * @see https://developers.doku.com/accept-payments/doku-checkout/integration-guide/backend-integration
 * @see https://developers.doku.com/get-started-with-doku-api/signature-component/non-snap
 */
class DokuClient implements PaymentGatewayInterface
{
    private const CHECKOUT_PATH = '/checkout/v1/payment';

    /** DOKU mengirim `expired_date` dalam waktu WIB, bukan UTC. */
    private const EXPIRY_TIMEZONE = 'Asia/Jakarta';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $clientId,
        private readonly string $secretKey,
        private readonly int $timeout = 20,
    ) {}

    public function createCheckout(Payable $payable): array
    {
        // callback_url/_cancel/_result: DOKU mengarahkan browser pelanggan
        // balik ke sini setelah bayar/batal — status SEBENARNYA tetap dari
        // webhook (parseNotification), bukan redirect ini (bisa lebih
        // lambat/cepat dari notifikasi server-to-server).
        $callbackUrl = $payable->paymentCallbackUrl();
        $customer = $payable->paymentCustomer();

        $payload = [
            'order' => [
                'amount' => $payable->paymentAmount(),
                'invoice_number' => $payable->paymentInvoiceNumber(),
                'currency' => 'IDR',
                'callback_url' => $callbackUrl,
                'callback_url_cancel' => $callbackUrl,
                'callback_url_result' => $callbackUrl,
                'language' => 'ID',
                'auto_redirect' => true,
                'line_items' => $payable->paymentLineItems(),
            ],
            'payment' => $this->paymentBlock($payable),
            'customer' => [
                'id' => $customer['id'],
                'name' => $customer['name'],
                'phone' => $customer['phone'],
                'email' => $customer['email'],
                'address' => $customer['address'],
                'postcode' => $customer['postcode'],
                'state' => $customer['province'],
                'city' => $customer['city'],
                'country' => 'ID',
            ],
        ];

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $body = $body === false ? '{}' : $body;

        $response = $this->send(self::CHECKOUT_PATH, $body);

        if ($response->failed()) {
            $this->fail($response->status(), $response->body());
        }

        $url = $response->json('response.payment.url');
        $token = $response->json('response.payment.token_id');

        if (! is_string($url) || $url === '' || ! is_string($token) || $token === '') {
            $this->fail($response->status(), 'payment url/token kosong pada respons');
        }

        return [
            'url' => $url,
            'reference' => $token,
            'expires_at' => $this->parseExpiry($response->json('response.payment.expired_date')),
        ];
    }

    public function verifyNotificationSignature(string $rawBody, array $headers, string $requestPath): bool
    {
        $clientId = $this->header($headers, 'Client-Id');
        $requestId = $this->header($headers, 'Request-Id');
        $timestamp = $this->header($headers, 'Request-Timestamp');
        $signature = $this->header($headers, 'Signature');

        if ($clientId === null || $requestId === null || $timestamp === null || $signature === null) {
            return false;
        }

        if (! hash_equals($this->clientId, $clientId)) {
            return false;
        }

        return hash_equals($this->signature($requestId, $timestamp, $requestPath, $rawBody), $signature);
    }

    public function parseNotification(string $rawBody): array
    {
        $data = json_decode($rawBody, true);

        if (! is_array($data)) {
            return ['invoice_number' => null, 'paid' => false, 'raw_status' => null];
        }

        $invoice = $data['order']['invoice_number'] ?? null;
        $status = $data['transaction']['status'] ?? null;

        return [
            'invoice_number' => is_string($invoice) && $invoice !== '' ? $invoice : null,
            'paid' => is_string($status) && mb_strtoupper($status) === 'SUCCESS',
            'raw_status' => is_string($status) ? $status : null,
        ];
    }

    private function parseExpiry(mixed $raw): ?Carbon
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            // Konversi ke timezone aplikasi WAJIB, bukan sekadar kosmetik:
            // cast `datetime` Eloquent menyimpan Carbon apa adanya (format
            // saja, tanpa konversi zona), jadi objek ber-offset +07:00 akan
            // ditulis ke DB sebagai jam WIB lalu dibaca balik sebagai UTC —
            // selisih 7 jam yang sama muncul lagi lewat pintu belakang.
            return Carbon::createFromFormat('YmdHis', $raw, self::EXPIRY_TIMEZONE)
                ->setTimezone((string) config('app.timezone', 'UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentBlock(Payable $payable): array
    {
        $payment = [
            'type' => 'SALE',
            'payment_method_types' => [],
        ];

        $dueMinutes = $payable->paymentDueMinutes();

        if ($dueMinutes !== null) {
            $payment['payment_due_date'] = $dueMinutes;
        }

        return $payment;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (mb_strtolower((string) $key) === mb_strtolower($name)) {
                return is_string($value) && $value !== '' ? $value : null;
            }
        }

        return null;
    }

    private function signature(string $requestId, string $timestamp, string $path, string $body): string
    {
        $digest = base64_encode(hash('sha256', $body, true));
        $component = "Client-Id:{$this->clientId}\nRequest-Id:{$requestId}\nRequest-Timestamp:{$timestamp}\nRequest-Target:{$path}\nDigest:{$digest}";

        return 'HMACSHA256='.base64_encode(hash_hmac('sha256', $component, $this->secretKey, true));
    }

    private function send(string $path, string $body): Response
    {
        $requestId = (string) Str::uuid();
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');

        $headers = [
            'Client-Id' => $this->clientId,
            'Request-Id' => $requestId,
            'Request-Timestamp' => $timestamp,
            'Signature' => $this->signature($requestId, $timestamp, $path, $body),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        return $this->client($headers)->send('POST', $path, ['body' => $body]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function client(array $headers): PendingRequest
    {
        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->timeout($this->timeout)
            ->withHeaders($headers)
            // Ulang HANYA untuk kegagalan transien — 4xx (mis. kanal belum
            // aktif, validasi body) bersifat deterministik, diulang pun sama.
            ->retry(2, 200, function (Throwable $e): bool {
                if ($e instanceof ConnectionException) {
                    return true;
                }

                $status = $e instanceof RequestException ? (int) $e->response->status() : 0;

                return $status >= 500 || $status === 429;
            }, throw: false);
    }

    private function fail(int $status, string $body): never
    {
        Log::error('DOKU API gagal', [
            'status' => $status,
            'body' => mb_substr($body, 0, 500),
        ]);

        $decoded = json_decode($body, true);
        $messages = is_array($decoded) ? ($decoded['error_messages'] ?? null) : null;
        $reason = is_array($messages) && is_string($messages[0] ?? null) ? $messages[0] : null;

        throw PaymentGatewayException::checkoutFailed($reason);
    }
}
