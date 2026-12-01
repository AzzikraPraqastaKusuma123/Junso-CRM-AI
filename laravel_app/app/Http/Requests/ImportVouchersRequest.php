<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Tambah kode ke batch yang sudah ada: tempel satu kode per baris, opsional
 * "KODE,Nama Partner". Partner di kolom terpisah berlaku untuk baris tanpa partner.
 */
class ImportVouchersRequest extends FormRequest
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
            'codes' => ['required', 'string', 'max:200000'],
            'partner' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'codes.required' => 'Tempelkan minimal satu kode voucher.',
        ];
    }
}
