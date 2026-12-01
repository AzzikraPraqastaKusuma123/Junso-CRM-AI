<?php

namespace App\Contracts;

use App\Models\Order;

/**
 * Abstraksi kurir agar provider lain bisa ditambahkan di proyek berikutnya
 * (CLAUDE.md "Reusability"). Implementasi pertama: LionParcelClient.
 */
interface ShippingProviderInterface
{
    /**
     * Daftar layanan + tarif untuk rute dan berat tertentu.
     *
     * @param  string  $originPostalCode  kode pos gudang asal
     * @param  string  $destinationPostalCode  kode pos tujuan
     * @param  int  $weightGrams  berat total — pembulatan minimum/kelipatan
     *                            1 kg dilakukan di dalam implementasi
     * @param  string|null  $destinationAreaId  kode area kurir tujuan (mis. Biteship
     *                                          area_id). Bila ada, dipakai sebagai
     *                                          acuan utama (lebih presisi dari kode
     *                                          pos yang bisa ambigu); kode pos jadi
     *                                          cadangan.
     * @return array<int, array{service: string, label: string, cost: int, etd: string|null}>
     */
    public function getRates(string $originPostalCode, string $destinationPostalCode, int $weightGrams, ?string $destinationAreaId = null): array;

    /**
     * Cari area/wilayah untuk pengisian alamat (provinsi → kota → kecamatan →
     * kode pos) dari satu kata kunci. Dipakai form alamat agar pengguna memilih
     * area yang DIJAMIN dikenali kurir (mencegah kode pos salah/tak terdaftar),
     * sekaligus mengisi keempat field sekaligus.
     *
     * `id` adalah kode area internal provider (mis. Biteship area_id) yang
     * disimpan di `addresses.courier_area_code` untuk ongkir/booking lebih presisi.
     *
     * @return array<int, array{id: string, label: string, province: string, city: string, district: string, postal_code: string}>
     */
    public function searchAreas(string $query): array;

    /**
     * Buat pengiriman untuk pesanan. Kembalikan nomor resi (waybill) untuk
     * ditampilkan ke pembeli, plus id tracking internal agregator bila berbeda
     * (mis. Biteship memakai tracking_id terpisah dari nomor resi untuk endpoint
     * pelacakan), plus id order di sistem provider (external_id — untuk ambil
     * detail label/pembatalan via API). Provider tanpa id terpisah isi null.
     *
     * @return array{waybill: string, tracking_id: string|null, external_id: string|null}
     */
    public function createShipment(Order $order): array;

    /**
     * Riwayat status tracking sebuah resi.
     *
     * @return array<int, array{status: string, description: string|null, timestamp: string}>
     */
    public function track(string $airwaybillNumber): array;
}
