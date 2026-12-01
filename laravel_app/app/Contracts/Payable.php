<?php

namespace App\Contracts;

/**
 * Sesuatu yang bisa dibayar lewat {@see PaymentGatewayInterface} — Order
 * (checkout produk) dan Membership (iuran Skin Club) sama-sama implement ini,
 * jadi satu gateway bisa dipakai untuk keduanya (CLAUDE.md "Reusability").
 */
interface Payable
{
    /** Dicocokkan ke invoice_number pada notifikasi/webhook gateway. */
    public function paymentInvoiceNumber(): string;

    /** Nominal tagihan sebenarnya (rupiah) — sumber kebenaran, bukan jumlah line item. */
    public function paymentAmount(): int;

    /**
     * Rincian baris tagihan untuk halaman hosted gateway — kosmetik saja,
     * TIDAK menentukan nominal yang ditagih (lihat paymentAmount()).
     *
     * @return array<int, array{id: string, name: string, quantity: int, price: int, sku: string}>
     */
    public function paymentLineItems(): array;

    /** URL redirect setelah pelanggan bayar/batal di halaman gateway. */
    public function paymentCallbackUrl(): string;

    /**
     * @return array{id: string, name: string, phone: string, email: string, address: string, postcode: string, province: string, city: string}
     */
    public function paymentCustomer(): array;

    /**
     * Sisa waktu bayar dalam MENIT, untuk membatasi umur sesi di gateway.
     * `null` = serahkan ke default gateway.
     *
     * Wajib dihitung dari SISA waktu (bukan durasi penuh) karena sesi bisa
     * dibuat ulang jauh setelah tagihan terbit — sesi gateway tidak boleh
     * hidup lebih lama dari batas bayar yang dijanjikan ke pelanggan.
     */
    public function paymentDueMinutes(): ?int;
}
