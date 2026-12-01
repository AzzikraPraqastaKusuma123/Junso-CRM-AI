<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCheckoutRequest extends FormRequest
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
            // Alamat wajib milik user yang sedang login.
            'address_id' => [
                'required', 'integer',
                Rule::exists('addresses', 'id')->where('user_id', $this->user()->id),
            ],
            'shipping_service' => ['required', 'string', 'max:50'],
            // Nomor Junso Skin Club (opsional). Validitas (milik sendiri & aktif)
            // diperiksa di server saat hitung diskon — input salah hanya berarti
            // tidak dapat diskon member, bukan error.
            'member_number' => ['nullable', 'string', 'max:20'],
            // Kode voucher (opsional). Beda dengan nomor member: kode yang
            // diisi tapi tidak sah = error, karena pembeli mengharapkan potongan.
            'voucher_code' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'address_id.required' => 'Pilih alamat pengiriman terlebih dahulu.',
            'shipping_service.required' => 'Pilih layanan pengiriman terlebih dahulu.',
        ];
    }
}
