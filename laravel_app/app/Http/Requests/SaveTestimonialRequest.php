<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi simpan/ubah testimoni. Dua foto (before & after) diunggah sebagai
 * file multipart; file lama dipertahankan via *_path, dihapus via remove_*.
 */
class SaveTestimonialRequest extends FormRequest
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
            'author' => ['required', 'string', 'max:120'],
            'product_caption' => ['nullable', 'string', 'max:200'],
            'quote' => ['required', 'string', 'max:1000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['boolean'],

            'before' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
            'before_path' => ['nullable', 'string', 'max:255'],
            'remove_before' => ['boolean'],

            'after' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
            'after_path' => ['nullable', 'string', 'max:255'],
            'remove_after' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'before.mimes' => 'Foto harus PNG, JPG, atau WEBP.',
            'before.max' => 'Ukuran foto maksimal 4 MB.',
            'after.mimes' => 'Foto harus PNG, JPG, atau WEBP.',
            'after.max' => 'Ukuran foto maksimal 4 MB.',
        ];
    }
}
