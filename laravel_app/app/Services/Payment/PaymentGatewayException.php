<?php

namespace App\Services\Payment;

use RuntimeException;

/**
 * Kegagalan domain pembayaran (gateway tidak merespons, kredensial belum
 * diatur, dll). Pesannya ramah untuk ditampilkan ke pengguna.
 */
class PaymentGatewayException extends RuntimeException
{
    public static function notConfigured(): self
    {
        return new self('Pembayaran online belum dikonfigurasi. Hubungi admin toko.');
    }

    public static function checkoutFailed(?string $reason = null): self
    {
        $suffix = $reason !== null && $reason !== '' ? " ({$reason})" : '';

        return new self("Gagal membuat sesi pembayaran{$suffix}. Silakan coba lagi.");
    }
}
