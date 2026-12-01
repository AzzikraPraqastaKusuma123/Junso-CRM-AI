<?php

namespace App\Contracts;

use Illuminate\Support\Carbon;

/**
 * Abstraksi gateway pembayaran otomatis agar provider lain bisa ditambahkan
 * di proyek berikutnya (CLAUDE.md "Reusability"). Implementasi pertama: DokuClient.
 * Generik lewat {@see Payable} — dipakai untuk Order (checkout produk) maupun
 * Membership (iuran Skin Club).
 */
interface PaymentGatewayInterface
{
    /**
     * Buat sesi pembayaran (halaman hosted) untuk satu Payable.
     *
     * @return array{url: string, reference: string, expires_at: Carbon|null}
     */
    public function createCheckout(Payable $payable): array;

    /**
     * Verifikasi keaslian notifikasi/webhook dari gateway memakai body mentah
     * (belum di-decode) dan header request yang diterima, dicocokkan terhadap
     * path endpoint webhook kita (dipakai sebagai komponen signature oleh
     * sebagian gateway).
     *
     * @param  array<string, string>  $headers
     */
    public function verifyNotificationSignature(string $rawBody, array $headers, string $requestPath): bool;

    /**
     * Ekstrak status pembayaran dari body notifikasi. `invoice_number` dicocokkan
     * ke {@see Payable::paymentInvoiceNumber()} milik Order/Membership terkait.
     * `paid` = true bila notifikasi ini menandakan pembayaran berhasil.
     *
     * @return array{invoice_number: string|null, paid: bool, raw_status: string|null}
     */
    public function parseNotification(string $rawBody): array;
}
