<?php

namespace App\Services\Shipping;

use RuntimeException;

/**
 * Kegagalan domain pengiriman (kurir tidak merespons, konfigurasi origin
 * belum diisi, dll). Pesannya ramah untuk ditampilkan ke pengguna
 * (docs/business-rules.md §7).
 */
class ShippingException extends RuntimeException
{
    public static function originNotConfigured(): self
    {
        return new self('Alamat gudang asal belum diatur. Hubungi admin toko.');
    }

    public static function ratesUnavailable(): self
    {
        return new self('Ongkir tidak tersedia saat ini, silakan coba lagi.');
    }

    public static function shipmentFailed(?string $reason = null): self
    {
        $suffix = $reason !== null && $reason !== '' ? " ({$reason})" : '';

        return new self("Gagal membuat resi{$suffix}. Cek Pengaturan Pengiriman (alamat/kode pos gudang, kurir aktif) lalu coba lagi.");
    }
}
