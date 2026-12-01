<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi buat/ubah batch voucher. Saat membuat batch baru, admin boleh
 * langsung menempelkan daftar kode (satu per baris).
 */
class SaveVoucherBatchRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'min_purchase' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'is_active' => ['boolean'],
            'codes' => ['nullable', 'string', 'max:200000'],
            'partner' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama batch wajib diisi.',
            'amount.required' => 'Nominal potongan wajib diisi.',
            'amount.min' => 'Nominal potongan minimal Rp 1.',
        ];
    }
}
