<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Pembuatan alamat — dipakai inline di checkout maupun CRUD penuh di
 * halaman Akun (ubah/hapus/atur default ada di Account\AddressController).
 */
class StoreAddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'label' => ['nullable', 'string', 'max:50'],
            'recipient_name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30'],
            'province' => ['required', 'string', 'max:100'],
            'city' => ['required', 'string', 'max:100'],
            'district' => ['required', 'string', 'max:100'],
            'postal_code' => ['required', 'string', 'max:10'],
            // ID area kurir (mis. Biteship area_id) dari pencarian alamat —
            // disimpan untuk ongkir/booking lebih presisi. Opsional agar input
            // manual lama tetap valid.
            'courier_area_code' => ['nullable', 'string', 'max:60'],
            'address_line' => ['required', 'string', 'max:500'],
        ];
    }
}
