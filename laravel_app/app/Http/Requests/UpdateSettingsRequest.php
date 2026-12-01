<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'bank_accounts' => ['nullable', 'array'],
            'bank_accounts.*.bank' => ['nullable', 'string', 'max:100'],
            'bank_accounts.*.account_number' => ['nullable', 'string', 'max:50'],
            'bank_accounts.*.account_holder' => ['nullable', 'string', 'max:100'],
            'origin_address' => ['nullable', 'string', 'max:500'],
            'origin_postal_code' => ['nullable', 'string', 'max:10'],
            // Koordinat gudang: wajib berpasangan (Lion menolak pickup tanpa keduanya).
            'origin_latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:origin_longitude'],
            'origin_longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:origin_latitude'],
            'biteship_api_key' => ['nullable', 'string', 'max:255'],
            'biteship_couriers' => ['nullable', 'string', 'max:255'],
            'biteship_shipper_name' => ['nullable', 'string', 'max:100'],
            'biteship_shipper_phone' => ['nullable', 'string', 'max:20'],
            'biteship_webhook_token' => ['nullable', 'string', 'max:255'],
            'doku_mode' => ['nullable', 'string', 'in:sandbox,production'],
            'doku_client_id' => ['nullable', 'string', 'max:255'],
            'doku_secret_key' => ['nullable', 'string', 'max:255'],
            'whatsapp_number' => ['nullable', 'string', 'max:20'],
            'admin_notification_email' => ['nullable', 'email', 'max:255'],
            'payment_deadline_hours' => ['required', 'integer', 'min:1', 'max:720'],
            'auto_complete_days' => ['required', 'integer', 'min:1', 'max:90'],
            'free_shipping_first_order_enabled' => ['boolean'],
            'announcement_enabled' => ['boolean'],
            'announcement_text' => ['nullable', 'string', 'max:120'],
            'points_rupiah_per_point' => ['required', 'integer', 'min:1'],
            'member_discount_threshold' => ['required', 'integer', 'min:0'],
            'member_discount_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'membership_fee' => ['required', 'integer', 'min:0'],
            'membership_duration_months' => ['required', 'integer', 'min:1', 'max:120'],
            'membership_benefit_text' => ['nullable', 'string', 'max:255'],
            'membership_bank' => ['nullable', 'string', 'max:100'],
            'membership_account_number' => ['nullable', 'string', 'max:50'],
            'membership_account_holder' => ['nullable', 'string', 'max:100'],
            'membership_facewash_promo_enabled' => ['boolean'],
            'membership_facewash_free_shipping_enabled' => ['boolean'],
            'membership_facewash_weight_grams' => ['required', 'integer', 'min:1', 'max:30000'],
            // alpha_dash (huruf/angka/-/_) memastikan ID tidak bisa menyuntik
            // karakter berbahaya saat di-render ke dalam <script> analytics.
            'analytics_ga4_id' => ['nullable', 'string', 'max:50', 'alpha_dash'],
            'analytics_meta_pixel_id' => ['nullable', 'string', 'max:50', 'alpha_dash'],
            'mail_host' => ['nullable', 'string', 'max:255'],
            'mail_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'mail_username' => ['nullable', 'string', 'max:255'],
            'mail_password' => ['nullable', 'string', 'max:255'],
            'mail_encryption' => ['nullable', 'string', 'in:tls,ssl'],
            'mail_from_address' => ['nullable', 'email', 'max:255'],
            'mail_from_name' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'analytics_ga4_id.alpha_dash' => 'ID Google Analytics hanya boleh huruf, angka, dan tanda hubung (mis. G-XXXXXXXXXX).',
            'analytics_meta_pixel_id.alpha_dash' => 'ID Meta Pixel hanya boleh huruf, angka, dan tanda hubung.',
            'origin_latitude.numeric' => 'Latitude harus angka desimal, mis. -6.137800 (pakai titik, bukan koma).',
            'origin_longitude.numeric' => 'Longitude harus angka desimal, mis. 106.782600 (pakai titik, bukan koma).',
            'origin_latitude.between' => 'Latitude harus antara -90 dan 90.',
            'origin_longitude.between' => 'Longitude harus antara -180 dan 180.',
            'origin_latitude.required_with' => 'Latitude wajib diisi bila longitude diisi.',
            'origin_longitude.required_with' => 'Longitude wajib diisi bila latitude diisi.',
        ];
    }
}
