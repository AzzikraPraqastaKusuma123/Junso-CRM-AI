<?php

namespace App\Http\Requests;

use App\Models\Membership;
use App\Services\SettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMembershipRequest extends FormRequest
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
        // Alamat terstruktur & pilihan kurir cuma wajib saat promo facewash
        // gratis aktif (butuh hitung ongkir). Saat promo mati, form balik ke
        // versi lama: cukup alamat bebas tanpa ongkir.
        $promoEnabled = app(SettingsService::class)->get('membership_facewash_promo_enabled');
        $shippingRule = $promoEnabled ? 'required' : 'nullable';

        return [
            // Wajib — kontak & alamat untuk pengiriman benefit.
            'phone' => ['required', 'string', 'max:30'],
            'address' => ['required', 'string', 'max:1000'],
            'shipping_province' => [$shippingRule, 'string', 'max:100'],
            'shipping_city' => [$shippingRule, 'string', 'max:100'],
            'shipping_district' => [$shippingRule, 'string', 'max:100'],
            'shipping_postal_code' => [$shippingRule, 'string', 'max:10'],
            'shipping_area_code' => [$shippingRule, 'string', 'max:60'],
            'shipping_service' => [$shippingRule, 'string', 'max:50'],

            // Survei — semua opsional.
            'skin_type' => ['nullable', Rule::in(array_keys(Membership::SKIN_TYPES))],
            'goals' => ['nullable', 'array'],
            'goals.*' => [Rule::in(array_keys(Membership::GOALS))],
            'interest' => ['nullable', Rule::in(array_keys(Membership::INTERESTS))],
            'birthdate' => ['nullable', 'date', 'before:today'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.required' => 'Nomor HP wajib diisi.',
            'address.required' => 'Alamat lengkap wajib diisi.',
            'shipping_province.required' => 'Pilih alamat lewat pencarian untuk hitung ongkir.',
            'shipping_service.required' => 'Pilih layanan pengiriman terlebih dahulu.',
        ];
    }
}
